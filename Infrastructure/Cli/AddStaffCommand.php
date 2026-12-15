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
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\UserRepository;
use Plugins\Hospital\Provider as HospitalProvider;
use Plugins\Tenancy\API\Contracts\TenantConnectionResolverContract;

/**
 * hospital:staff:add — one staff account, from a terminal.
 *
 *   hkm cli hospital:staff:add --slug=redsea --username=amina \
 *           --name="Amina Hassan" --role=nurse
 *
 * ────────────────────────────────────────────────────────────────────────────
 * THE CONSOLE IS STILL THE NORMAL WAY, AND THIS SAYS SO
 * ────────────────────────────────────────────────────────────────────────────
 *
 * `hospital:open` refuses to run on a hospital that already has users, and
 * tells the operator to add staff from inside the application — because there
 * the audit log records WHICH SIGNED-IN PERSON created the account. That
 * reasoning is unchanged and this command does not replace it.
 *
 * It exists for the cases the console cannot serve:
 *
 *   · the owner is locked out and somebody has to be let back in;
 *   · a deployment is being seeded from a script, before anyone has signed in;
 *   · a hospital was opened on a machine nobody can reach a browser from.
 *
 * So the account it writes is stamped `device_id = 'cli'` rather than a user
 * id, which is the honest record: no signed-in person created it. A row added
 * this way is visibly different from one added in the console, which is the
 * property the console's audit trail was protecting.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * THE PASSWORD IS GENERATED, NOT ACCEPTED
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Same rule as `hospital:open`, for the same reason: a password passed on a
 * command line is in `ps`, in the shell history, and in the CI log of whoever
 * ran it. It is printed once, and the account must replace it at first
 * sign-in.
 */
final class AddStaffCommand extends AbstractCommand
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
        $this->name        = 'hospital:staff:add';
        $this->description = 'Add one staff account to a hospital (the console is the normal way)';

        $this->addOption('slug', '', 'The hospital, as `hospital:list` shows it', acceptsValue: true);
        $this->addOption('username', '', 'Sign-in name, unique within the hospital', acceptsValue: true);
        $this->addOption('name', '', 'Full name as it appears on screens and receipts', acceptsValue: true, default: '');
        $this->addOption('role', '', $this->roleHelp(), acceptsValue: true, default: '');
        $this->addOption('phone', '', 'Phone number', acceptsValue: true, default: '');
        $this->addOption('branch', '', 'Branch CODE, e.g. RS. Defaults to the only branch', acceptsValue: true, default: '');
    }

    /**
     * The accepted roles, READ FROM THE ENUM rather than typed.
     *
     * This line used to be a literal, and it said
     * `owner|admin|cashier|triage|nurse|doctor|lab|pharmacy` long after five
     * more roles existed. It was written beside the first eight cases of Role
     * and nothing moved it when `radiographer`, `midwife`, `theatre`,
     * `bloodbank` and `records` were added — so `--help` told an operator
     * those five were not accepted, while `handle()` accepted them happily.
     * The error paths below already derive their list from `Role::cases()`,
     * which is why they stayed right; this is the same fix applied here.
     *
     * `AbstractCommand::printHelp()` pads the option label to 20 columns and
     * does NOT wrap a long description, so the continuation lines carry that
     * indent themselves. 22 = 2 (the renderer's leading indent) + 20.
     */
    private function roleHelp(): string
    {
        $lines = [];
        $line  = '';

        foreach (array_column(Role::cases(), 'value') as $role) {
            $candidate = $line === '' ? $role : $line . ', ' . $role;

            if (mb_strlen($candidate) > 48) {
                $lines[] = $line . ',';
                $line    = $role;

                continue;
            }

            $line = $candidate;
        }

        $lines[] = $line;

        return 'One of: ' . implode("\n" . str_repeat(' ', 22) . '        ', $lines);
    }

    protected function handle(): int
    {
        $slug     = strtolower(trim((string) $this->option('slug', '')));
        $username = strtolower(trim((string) $this->option('username', '')));
        $roleName = strtolower(trim((string) $this->option('role', '')));

        if ($slug === '' || $username === '' || $roleName === '') {
            $this->error('Required: --slug <hospital> --username <name> --role <role>');
            $this->muted('  roles: ' . implode(', ', array_column(Role::cases(), 'value')));

            return self::FAILURE;
        }

        if (preg_match('/^[a-z0-9._-]{2,32}$/', $username) !== 1) {
            $this->error("Invalid --username [{$username}] — 2-32 of a-z, 0-9, dot, underscore, hyphen.");

            return self::FAILURE;
        }

        $role = Role::tryFrom($roleName);

        if ($role === null) {
            $this->error("Unknown --role [{$roleName}].");
            $this->muted('  roles: ' . implode(', ', array_column(Role::cases(), 'value')));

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

        try {
            $db = $this->connections->for((string) $tenant['tenant_id']);
        } catch (\Throwable $e) {
            $this->error("Could not open the hospital's database: {$e->getMessage()}");

            return self::FAILURE;
        }

        $branch = $this->branch($db, (string) $this->option('branch', ''));

        if ($branch === null) {
            return self::FAILURE;
        }

        // Checked before the insert so the failure is a sentence rather than a
        // UNIQUE-constraint message naming an index.
        // `uq_hms_user_username` spans voided rows as well, because voiding
        // keeps the row so the deactivation reaches the cloud (6.1). So a
        // deactivated account still holds its name, and saying which it is
        // saves the operator guessing why a free-looking name is refused.
        $taken = $db->queryOne(
            'SELECT is_voided FROM hms_users WHERE username = :u',
            ['u' => $username],
        );

        if ($taken !== null) {
            $this->error(
                (int) $taken['is_voided'] === 1
                    ? "[{$username}] belonged to a DEACTIVATED account, which still holds the name."
                    . ' Reinstate that account instead, or pick another name.'
                    : "[{$username}] is already a sign-in name at this hospital.",
            );

            return self::FAILURE;
        }

        $fullName = trim((string) $this->option('name', '')) ?: $username;
        $phone    = trim((string) $this->option('phone', '')) ?: null;
        $password = $this->mintPassword();
        $now      = new \DateTimeImmutable('now');
        $userId   = Uuid::v4()->value;

        $container = $this->hospitalScope($db);

        /** @var TransactionManager $transaction */
        $transaction = $container->make(TransactionManager::class);

        /** @var SequenceRepository $sequences */
        $sequences = $container->makeInScope(SequenceRepository::class, 'hospital.operations');

        /** @var UserRepository $users */
        $users = $container->makeInScope(UserRepository::class, 'hospital.operations');

        // One transaction, and the revision reserved FIRST inside it — see
        // SequenceRepository::nextRevision(). `hospital:open` skips this
        // because it runs on an empty database with nothing to contend with;
        // here the hospital is live, and the user row and its role row must
        // reach a sync peer as one revision or neither.
        $transaction->begin();

        try {
            $rev = $sequences->nextRevision($branch['id'], $now->format('Y-m-d H:i:s'));

            // device_id 'cli', user_id null: nobody signed in authorised this.
            // The console stamps the operator who clicked, and the difference
            // between the two rows is the audit trail doing its job.
            $stamp = WriteStamp::of($branch['id'], null, 'cli', $now, $rev);

            $users->insert([
                'id'                   => $userId,
                'username'             => $username,
                'password_hash'        => password_hash($password, PASSWORD_DEFAULT),
                'full_name'            => $fullName,
                'phone'                => $phone,
                'is_active'            => 1,
                'failed_attempts'      => 0,
                'locked_until'         => null,
                'last_login_at'        => null,
                'must_change_password' => 1,
            ], $stamp);

            $users->replaceRoles(
                $userId,
                [['id' => Uuid::v4()->value, 'role' => $role->value]],
                $stamp,
            );

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollback();

            $this->error("Could not add [{$username}]: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->success("Added [{$username}] to {$tenant['name']} as {$role->value}.");
        $this->newLine();
        $this->alertWarning('Shown once — it is stored only as a hash', [
            "hospital   {$slug}",
            "branch     {$branch['name']}  ({$branch['code']})",
            "username   {$username}",
            "password   {$password}",
            '',
            'They choose their own password at first sign-in. Until they do,',
            'every screen but that one is refused.',
        ]);

        return self::SUCCESS;
    }

    /**
     * The branch to put them in.
     *
     * With one branch the choice is not a choice, so it is made silently. With
     * several it must be stated: a cashier filed under the wrong branch takes
     * that branch's till, and the number sequences are per branch.
     *
     * @return array{id: string, code: string, name: string}|null
     */
    private function branch(DatabasePort $db, string $wanted): ?array
    {
        $wanted = strtoupper(trim($wanted));

        if ($wanted !== '') {
            $row = $db->queryOne(
                'SELECT id, code, name FROM hms_branches WHERE code = :c AND is_voided = 0',
                ['c' => $wanted],
            );

            if ($row === null) {
                $this->error("No branch with code [{$wanted}] at this hospital.");
                $this->listBranches($db);
            }

            return $row === null ? null : [
                'id' => (string) $row['id'], 'code' => (string) $row['code'], 'name' => (string) $row['name'],
            ];
        }

        $rows = $db->query('SELECT id, code, name FROM hms_branches WHERE is_voided = 0 ORDER BY code');

        if ($rows === []) {
            $this->error('This hospital has no branches yet — run `hospital:open` first.');

            return null;
        }

        if (\count($rows) > 1) {
            $this->error('This hospital has several branches — say which with --branch=<CODE>.');
            $this->listBranches($db);

            return null;
        }

        return [
            'id'   => (string) $rows[0]['id'],
            'code' => (string) $rows[0]['code'],
            'name' => (string) $rows[0]['name'],
        ];
    }

    private function listBranches(DatabasePort $db): void
    {
        foreach ($db->query('SELECT code, name FROM hms_branches WHERE is_voided = 0 ORDER BY code') as $b) {
            $this->muted("  {$b['code']}  {$b['name']}");
        }
    }

    /**
     * A ModuleContainer in the Hospital module's scope, on THIS hospital's
     * database — see OpenHospitalCommand::hospitalScope() for why the
     * DatabasePort must be bound as an INSTANCE rather than resolved.
     */
    private function hospitalScope(DatabasePort $db): ModuleContainer
    {
        $container = new ModuleContainer($this->core);
        $container->setScope('hospital.operations');
        $container->instance(DatabasePort::class, $db);
        $container->instance(TransactionManager::class, new TransactionManager($db));

        (new HospitalProvider())->register($container);

        return $container;
    }

    /** Readable aloud down a phone line: no O/0, no l/1/I. */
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
