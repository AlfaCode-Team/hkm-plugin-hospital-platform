<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Infrastructure\Cli;

use AlfacodeTeam\PhpIoCli\AbstractCommand;
use AlfacodeTeam\PhpServicePlatform\Kernel\Container\CoreContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Container\ModuleContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\BranchRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\UserRepository;
use Plugins\Hospital\Provider as HospitalProvider;
use Plugins\Tenancy\API\Contracts\TenantConnectionResolverContract;

/**
 * hospital:open — give a provisioned hospital its first branch and its owner.
 *
 *   hospital:open --slug=redsea --branch="Red Sea — Main" --branch-code=RS
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY THIS IS A SEPARATE STEP FROM `hospital:add`
 * ────────────────────────────────────────────────────────────────────────────
 *
 * `hospital:add` creates a database and 33 empty tables. Nothing can be done
 * with it: `POST /auth/login` needs a user, and the Hospital plugin's own
 * `createUser` needs an authenticated owner to call it. The first owner can
 * only come from outside the request cycle, which is what this is.
 *
 * It is separate because it is the step that MINTS A CREDENTIAL. Keeping it out
 * of provisioning means `hospital:add` can be run by automation — a deploy
 * script, a CI job — while the moment a password exists stays an act a person
 * performs and sees the output of.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * THE PASSWORD IS GENERATED, NOT ACCEPTED
 * ────────────────────────────────────────────────────────────────────────────
 *
 * There is no `--password`. A password on a command line is in `ps`, in the
 * shell history file, and in the CI log of whoever runs it. The generated one
 * is printed once and the account is flagged `must_change_password`, so the
 * owner replaces it on first sign-in — the Hospital plugin's AuthenticateStage
 * refuses every other route until they do.
 */
final class OpenHospitalCommand extends AbstractCommand
{
    public function __construct(
        private readonly DatabasePort $central,
        private readonly TenantConnectionResolverContract $connections,
        private readonly CoreContainer $core,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->name        = 'hospital:open';
        $this->description = 'Create a provisioned hospital\'s first branch and its owner account';

        $this->addOption('slug', '', 'The hospital, as registered by hospital:add', acceptsValue: true);
        $this->addOption('branch', '', 'Display name of the first branch', acceptsValue: true, default: '');
        $this->addOption('branch-code', '', 'Short code printed on receipts and patient numbers, e.g. RS', acceptsValue: true, default: '');
        $this->addOption('owner', '', 'Username for the owner account', acceptsValue: true, default: 'owner');
    }

    protected function handle(): int
    {
        $slug = strtolower(trim((string) $this->option('slug', '')));

        if ($slug === '') {
            $this->error('Required: --slug <hospital>');

            return self::FAILURE;
        }

        $tenant = $this->central->queryOne(
            'SELECT tenant_id, name FROM tenants WHERE slug = :slug AND deleted_at IS NULL',
            ['slug' => $slug],
        );

        if ($tenant === null) {
            $this->error("No hospital registered with slug [{$slug}]. Run `hospital:list`.");

            return self::FAILURE;
        }

        $branchCode = strtoupper(trim((string) $this->option('branch-code', ''))) ?: strtoupper(substr($slug, 0, 2));
        $branchName = trim((string) $this->option('branch', '')) ?: ((string) $tenant['name'] . ' — Main');
        $username   = strtolower(trim((string) $this->option('owner', 'owner'))) ?: 'owner';

        if (preg_match('/^[A-Z0-9]{1,8}$/', $branchCode) !== 1) {
            $this->error("Invalid --branch-code [{$branchCode}] — 1-8 upper-case letters or digits.");

            return self::FAILURE;
        }

        try {
            $db = $this->connections->for((string) $tenant['tenant_id']);
        } catch (\Throwable $e) {
            $this->error("Could not open the hospital's database: {$e->getMessage()}");

            return self::FAILURE;
        }

        // Never seed a hospital that is already in use. Two owners and two
        // "main" branches is not a duplicate row — patient numbers are minted
        // per branch code, so a second branch sharing a code mints numbers that
        // collide with ones already printed and handed to patients.
        if ((int) ($db->queryOne('SELECT COUNT(*) AS n FROM hms_users')['n'] ?? 0) > 0) {
            $this->error(
                "Hospital [{$slug}] already has users — it is open. "
                . 'Add staff from inside the application, where the audit log records who did it.',
            );

            return self::FAILURE;
        }

        $container = $this->hospitalScope($db);
        $now       = new \DateTimeImmutable('now');
        $branchId  = Uuid::v4()->value;
        $password  = $this->mintPassword();

        $stamp = WriteStamp::of($branchId, null, 'commissioning', $now, 1);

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

        $userId = Uuid::v4()->value;

        /** @var UserRepository $users */
        $users = $container->makeInScope(UserRepository::class, 'hospital.operations');
        $users->insert([
            'id'                   => $userId,
            'branch_id'            => $branchId,
            'username'             => $username,
            'password_hash'        => password_hash($password, PASSWORD_DEFAULT),
            'full_name'            => 'Owner',
            'phone'                => null,
            'is_active'            => 1,
            'failed_attempts'      => 0,
            'locked_until'         => null,
            'last_login_at'        => null,
            'must_change_password' => 1,
        ], $stamp);

        $users->replaceRoles(
            $userId,
            [['id' => Uuid::v4()->value, 'role' => Role::Owner->value]],
            $stamp,
        );

        $this->success("Hospital [{$slug}] is open.");
        $this->newLine();
        $this->alertWarning('Shown once — it is stored only as a hash', [
            "branch     {$branchName}  ({$branchCode})",
            "username   {$username}",
            "password   {$password}",
            '',
            'The account must choose its own password at first sign-in; until it',
            'does, every route but the password change is refused.',
        ]);

        return self::SUCCESS;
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
    private function hospitalScope(DatabasePort $db): ModuleContainer
    {
        $core = $this->core;

        $container = new ModuleContainer($core);
        $container->setScope('hospital.operations');
        $container->instance(DatabasePort::class, $db);
        $container->instance(TransactionManager::class, new TransactionManager($db));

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
