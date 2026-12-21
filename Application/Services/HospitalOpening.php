<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Container\CoreContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Container\ModuleContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\Hospital\API\Contracts\PasswordSetupContract;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\BranchRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\UserRepository;
use Plugins\Hospital\Provider as HospitalProvider;
use Plugins\HospitalPlatform\API\Contracts\HospitalOpeningContract;
use Plugins\Tenancy\API\Contracts\TenantConnectionResolverContract;

/**
 * {@see HospitalOpeningContract} — lifted out of `hospital:open` so a browser
 * and a terminal reach the same code.
 *
 * Everything in here was already true of the command, and the reasoning is kept
 * beside the lines it explains rather than summarised away.
 */
final readonly class HospitalOpening implements HospitalOpeningContract
{
    public function __construct(
        private DatabasePort $central,
        private TenantConnectionResolverContract $connections,
        private CoreContainer $core,
    ) {
    }

    public function open(string $slug, string $branchName, string $branchCode, array $owner = []): array
    {
        $slug = strtolower(trim($slug));

        $tenant = $this->central->queryOne(
            'SELECT tenant_id, name FROM tenants WHERE slug = :slug AND deleted_at IS NULL',
            ['slug' => $slug],
        );

        if ($tenant === null) {
            throw new \DomainException("No hospital registered with slug [{$slug}].");
        }

        $tenantId   = (string) $tenant['tenant_id'];
        $branchCode = strtoupper(trim($branchCode)) ?: strtoupper(substr($slug, 0, 2));
        $branchName = trim($branchName) ?: ((string) $tenant['name'] . ' — Main');

        if (preg_match('/^[A-Z0-9]{1,8}$/', $branchCode) !== 1) {
            throw new \DomainException(
                "Invalid branch code [{$branchCode}] — 1 to 8 upper-case letters or digits.",
            );
        }

        $username = strtolower(trim((string) ($owner['username'] ?? 'owner'))) ?: 'owner';

        if (preg_match('/^[a-z0-9._-]{3,64}$/', $username) !== 1) {
            throw new \DomainException(
                'The owner username must be 3 to 64 letters, digits, dots, dashes or underscores.',
            );
        }

        $fullName   = trim((string) ($owner['full_name'] ?? '')) ?: 'Owner';
        $phone      = trim((string) ($owner['phone'] ?? '')) ?: null;
        $credential = ($owner['credential'] ?? self::CREDENTIAL_PASSWORD) === self::CREDENTIAL_LINK
            ? self::CREDENTIAL_LINK
            : self::CREDENTIAL_PASSWORD;

        $email = strtolower(trim((string) ($owner['email'] ?? '')));

        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \DomainException('That owner email address is not usable.');
        }

        // A link with nowhere to send it is the one combination that produces a
        // hospital nobody can sign in to, so it is refused here rather than
        // discovered when the mail does not arrive.
        if ($credential === self::CREDENTIAL_LINK && $email === '') {
            throw new \DomainException(
                'Email the owner a sign-in link, or generate a password — a link needs an address.',
            );
        }

        try {
            $db = $this->connections->for($tenantId);
        } catch (\Throwable $e) {
            throw new \RuntimeException(
                "Could not open the hospital's database: {$e->getMessage()}",
                previous: $e,
            );
        }

        // Never seed a hospital that is already in use. Two owners and two
        // "main" branches is not a duplicate row — patient numbers are minted
        // per branch code, so a second branch sharing a code mints numbers that
        // collide with ones already printed and handed to patients.
        if ((int) ($db->queryOne('SELECT COUNT(*) AS n FROM hms_users')['n'] ?? 0) > 0) {
            throw new \DomainException(
                "Hospital [{$slug}] already has users — it is open. Add staff from inside the "
                . 'application, where the audit log records who did it.',
            );
        }

        $txn       = new TransactionManager($db);
        $container = $this->hospitalScope($db, $txn);
        $now       = new \DateTimeImmutable('now');
        $branchId  = Uuid::v4()->value;
        $userId    = Uuid::v4()->value;

        // For a link, the account is created with a password nobody is told and
        // nobody can use: 32 random bytes, hashed, never printed and never
        // returned. The link is the only way in, which is what makes "the owner
        // is the first person to know this password" literally true.
        $password = $credential === self::CREDENTIAL_PASSWORD
            ? $this->mintPassword()
            : bin2hex(random_bytes(32));

        $stamp = WriteStamp::of($branchId, null, 'commissioning', $now, 1);

        // ONE transaction over every write that opens a hospital, because a
        // hospital opened halfway is worse than one not opened at all. There
        // are five: the branch, its revision claim, the owner, the owner's
        // roles, and — on the link path — the one-time setup token.
        //
        // Each failure in between is a state somebody then has to explain. A
        // branch with no owner reads as an empty hospital and invites a second
        // open(), which the user-count guard above then refuses forever. An
        // owner with no roles row signs in and sees nothing, because every
        // permission in this product is a role lookup. And nextRevision() is
        // written for a caller that holds a transaction — its own comment says
        // a concurrent creator "loses on the unique index and the caller's
        // transaction rolls back".
        //
        // The password and token are minted ABOVE this block but are only
        // shown after it commits, so a rollback takes the account they belong
        // to away with them.
        $txn->begin();

        try {
            /** @var BranchRepository $branches */
            $branches = $container->makeInScope(BranchRepository::class, 'hospital.operations');
            $branches->insert([
                'id'        => $branchId,
                'code'      => $branchCode,
                'name'      => $branchName,
                'address'   => null,
                'phone'     => null,
                'is_active' => 1,
            ], $stamp);

            // Claim revision 1 so this branch row and the hospital's own first write
            // do not both believe they are revision 1 — a sync peer reading
            // `rev > 0` would otherwise receive one of them and not the other.
            /** @var SequenceRepository $sequences */
            $sequences = $container->makeInScope(SequenceRepository::class, 'hospital.operations');
            $sequences->nextRevision($branchId, $now->format('Y-m-d H:i:s'));

            /** @var UserRepository $users */
            $users = $container->makeInScope(UserRepository::class, 'hospital.operations');
            $users->insert([
                'id'            => $userId,
                'branch_id'     => $branchId,
                'username'      => $username,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'full_name'     => $fullName,
                'phone'         => $phone,
                'email'         => $email === '' ? null : $email,
                'is_active'     => 1,
                'failed_attempts' => 0,
                'locked_until'    => null,
                'last_login_at'   => null,
                // Only meaningful for the handover path: somebody else typed that
                // password, so it has to be replaced. A link-opened account chooses
                // its own on the way in and the flag is cleared there.
                'must_change_password' => $credential === self::CREDENTIAL_PASSWORD ? 1 : 0,
            ], $stamp);

            $users->replaceRoles(
                $userId,
                [['id' => Uuid::v4()->value, 'role' => Role::Owner->value]],
                $stamp,
            );

            $token     = null;
            $expiresAt = null;

            if ($credential === self::CREDENTIAL_LINK) {
                /** @var PasswordSetupContract $links */
                $links  = $container->makeInScope(PasswordSetupContract::class, 'hospital.operations');
                $issued = $links->issue($userId, PasswordSetupContract::PURPOSE_SETUP);

                $token     = $issued['token'];
                $expiresAt = $issued['expires_at'];
            }

            $txn->commit();
        } catch (\Throwable $e) {
            $txn->rollback();

            // Rethrown unwrapped: the caller separates a refusal it can show
            // from a fault it cannot by catching \DomainException, and
            // wrapping would flatten the two into one unreadable thing.
            throw $e;
        }

        return [
            'tenantId'   => $tenantId,
            'branchId'   => $branchId,
            'branchCode' => $branchCode,
            'branchName' => $branchName,
            'userId'     => $userId,
            'username'   => $username,
            'email'      => $email === '' ? null : $email,
            'password'   => $credential === self::CREDENTIAL_PASSWORD ? $password : null,
            'token'      => $token,
            'expiresAt'  => $expiresAt,
        ];
    }

    public function isOpen(string $slug): ?bool
    {
        $tenant = $this->central->queryOne(
            'SELECT tenant_id FROM tenants WHERE slug = :slug AND deleted_at IS NULL',
            ['slug' => strtolower(trim($slug))],
        );

        if ($tenant === null) {
            return null;
        }

        // Every failure below is the same answer — "cannot tell" — and each is
        // a real one on this fleet: a hospital whose credentials are wrong, a
        // SQLite file that was never created, and a hospital provisioned but
        // not migrated, which has no `hms_users` table for the count to read.
        try {
            $db  = $this->connections->for((string) $tenant['tenant_id']);
            $row = $db->queryOne('SELECT COUNT(*) AS n FROM hms_users');
        } catch (\Throwable) {
            return null;
        }

        // No row at all from a COUNT is something no driver does, so it is not
        // "nobody is in there" — it is another shape of "cannot tell", and
        // answering `false` to it would offer the form that creates an owner.
        if ($row === null) {
            return null;
        }

        return (int) ($row['n'] ?? 0) > 0;
    }

    /**
     * A ModuleContainer in the Hospital module's scope, on THIS hospital's
     * database.
     *
     * Binding the tenant's DatabasePort as an INSTANCE is what makes the whole
     * thing correct: the Hospital plugin's `Connection` resolves DatabasePort
     * once per container and every one of its repositories shares that, so one
     * binding here puts all of them — and the TransactionManager — on the same
     * connection to the same hospital. Resolve it from the core instead and
     * they would all quietly write to the CENTRAL database, which has no
     * `hms_users` table at all.
     */
    private function hospitalScope(DatabasePort $db, TransactionManager $txn): ModuleContainer
    {
        // Nothing in the kernel binds CoreContainer::class, so a caller that
        // resolved one through plain autowiring holds a brand-new EMPTY
        // container rather than the application's. Everything below would then
        // appear to work and fail much later, inside a provider, on a missing
        // port. `Provider::boot()` binds the real one; this is the assertion
        // that says so out loud if it ever stops.
        if (!$this->core->has(DatabasePort::class)) {
            throw new \RuntimeException(
                'HospitalOpening was given a CoreContainer that resolves no DatabasePort, '
                . 'which means it is an autowired empty container and not the application\'s. '
                . 'See HospitalPlatform\Provider::boot().',
            );
        }

        $container = new ModuleContainer($this->core);
        $container->setScope('hospital.operations');
        $container->instance(DatabasePort::class, $db);
        // The caller's own manager, not a second one built here: open() runs
        // every write below inside one transaction on it, and the repositories
        // resolved out of this container have to be counting the same depth.
        $container->instance(TransactionManager::class, $txn);

        (new HospitalProvider())->register($container);

        return $container;
    }

    /**
     * A password a person can read off a screen and type correctly.
     *
     * No characters that look alike (O/0, l/1/I) — this is read aloud down a
     * phone line to a hospital administrator at least as often as it is copied.
     */
    private function mintPassword(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
        $max      = \strlen($alphabet) - 1;
        $password = '';

        for ($i = 0; $i < 14; ++$i) {
            $password .= $alphabet[random_int(0, $max)];
        }

        return $password;
    }
}
