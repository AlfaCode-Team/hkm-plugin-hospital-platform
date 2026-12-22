<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Container\CoreContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Container\ModuleContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Domain\Services\BranchDetails;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\BranchRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\HospitalPlatform\API\Contracts\HospitalBranchesContract;
use Plugins\HospitalPlatform\Application\Support\HospitalScope;
use Plugins\Tenancy\API\Contracts\TenantConnectionResolverContract;

/**
 * {@see HospitalBranchesContract} — a hospital's branches, from outside it.
 *
 * The shape is {@see HospitalOpening}'s and deliberately so: open the tenant's
 * database through the Tenancy resolver, build a `hospital.operations` scope on
 * that connection ({@see HospitalScope}), and write through the hospital's OWN
 * repositories. Writing `hms_branches` with hand-rolled SQL from here would be
 * a second definition of what a branch row is, and the first thing it would get
 * wrong is the sync tail — `rev`, `device_id` and the revision claim below.
 *
 * ── EVERYTHING THIS DOES, THE HOSPITAL IS TOLD ABOUT ────────────────────────
 * A branch appearing, and a sync key being replaced, are among the largest
 * things that can happen to a multi-branch hospital, and they happen here —
 * from a console nobody at that hospital can see. So each one writes a line
 * into the HOSPITAL's own audit log as well as the platform's, because 3.4's
 * log is the record of what happened to this hospital and "a branch I did not
 * create appeared overnight" is precisely what an owner should be able to look
 * up. See {@see note()}.
 */
final readonly class HospitalBranches implements HospitalBranchesContract
{
    /**
     * The device recorded against rows this console writes.
     *
     * The same word {@see HospitalOpening} stamps the first branch with. It is
     * not a lie about a machine: `device_id` answers "which node wrote this",
     * and the honest answer for both is "nothing clinical did — the hospital was
     * being set up". A branch node that later syncs writes its own id.
     */
    private const string DEVICE = 'commissioning';

    /**
     * The name against the hospital's audit lines for work done from here.
     *
     * `user_id` stays null, because there is no user in this hospital who did
     * it. The username is what an owner reads in the log, and it has to say
     * plainly that the action came from outside: a blank there reads like a
     * glitch, and any staff name there would be false.
     */
    private const string ACTOR = 'platform support';

    public function __construct(
        private TenantConnectionResolverContract $connections,
        private CoreContainer $core,
    ) {
    }

    public function forHospital(string $tenantId): array
    {
        $db        = $this->open($tenantId);
        $container = $this->hospitalScope($db, new TransactionManager($db));

        /** @var BranchRepository $branches */
        $branches = $container->makeInScope(BranchRepository::class, HospitalScope::NAME);

        // activeOnly: false — a closed branch is exactly what an operator is
        // looking for when they ask why a node stopped syncing, and hiding it
        // would also let its code be "available" to a new branch, minting
        // numbers that collide with the ones it already printed.
        return $branches->all(activeOnly: false);
    }

    public function add(string $tenantId, array $branch): array
    {
        // ONE definition of what a branch row looks like, shared with the
        // hospital's own AdminService::createBranch() — see {@see BranchDetails}.
        //
        // Its code rule is 2 to 8, not HospitalOpening's 1 to 8. A
        // one-character prefix is legal on the FIRST branch because a
        // single-branch hospital has nothing to collide with and some already
        // exist; a second branch is being added next to numbers that are
        // already printed, and "D" beside "DM" is the pair a person misreads
        // off a receipt.
        $clean = BranchDetails::clean($branch);
        $code  = $clean['code'];

        $db        = $this->open($tenantId);
        $txn       = new TransactionManager($db);
        $container = $this->hospitalScope($db, $txn);

        /** @var BranchRepository $branches */
        $branches = $container->makeInScope(BranchRepository::class, HospitalScope::NAME);

        // Refused here rather than left to the unique index, which would
        // surface as a driver error nobody can act on. Closed branches count:
        // see forHospital().
        if ($branches->findByCode($code) !== null) {
            throw new \DomainException(
                "Branch code [{$code}] is already in use at this hospital.",
            );
        }

        // THE FIRST BRANCH IS NOT THIS PATH. A hospital with no branches has
        // not been opened, so it also has no owner — and a branch nobody can
        // sign in to look at is not a hospital that works. Say which button.
        if ($branches->all(activeOnly: false) === []) {
            throw new \DomainException(
                'This hospital has no branches yet, so it has never been opened. '
                . 'Open it first — that creates the first branch together with the '
                . 'owner account that can sign in to it.',
            );
        }

        $now      = new \DateTimeImmutable('now');
        $branchId = Uuid::v4()->value;

        // 256 bits, and the ONLY moment it exists where a person can read it.
        $syncKey = bin2hex(random_bytes(32));

        /** @var SequenceRepository $sequences */
        $sequences = $container->makeInScope(SequenceRepository::class, HospitalScope::NAME);

        // ONE transaction, because these are two writes that are only correct
        // together — and because the second is WRITTEN for a caller that holds
        // one: SequenceRepository::nextRevision() says a concurrent creator
        // "loses on the unique index and the caller's transaction rolls back",
        // which is only true if there is a transaction to roll back.
        //
        // Without it, a failure between the two leaves a branch row stamped
        // rev 1 with no `hms_sync_state` row and a sync key the operator has
        // already read off the screen. The node's first write then claims
        // revision 1 a second time — precisely the collision the revision
        // claim exists to prevent, arrived at by the code that prevents it.
        $txn->begin();

        try {
            // THE REVISION IS TAKEN FIRST, and the row is stamped with what it
            // returned — the order UnitOfWork uses for every write inside the
            // hospital. Each branch counts its own revisions from 1, so without
            // this the branch row and the node's first write would both believe
            // they are revision 1 and a peer reading `rev > 0` would be served
            // one of them and never the other.
            $rev   = $sequences->nextRevision($branchId, $now->format('Y-m-d H:i:s'));
            $stamp = WriteStamp::of($branchId, null, self::DEVICE, $now, $rev);

            $branches->insert([
                'id'            => $branchId,
                'code'          => $clean['code'],
                'name'          => $clean['name'],
                'address'       => $clean['address'],
                'phone'         => $clean['phone'],
                'is_active'     => 1,
                // The DIGEST, never the key — the row is readable by anyone who
                // can read the database, and the key is what authenticates a
                // node to this cloud.
                'sync_key_hash' => hash('sha256', $syncKey),
            ], $stamp);

            $txn->commit();
        } catch (\Throwable $e) {
            $txn->rollback();

            // Rethrown as it is, NOT wrapped in a ServiceException. The caller
            // separates a refusal it can show from a fault it cannot by
            // catching \DomainException, and the duplicate-code race this
            // rollback exists for arrives as a RepositoryException that the
            // generic arm already reports. Wrapping would flatten both into
            // one unreadable thing.
            throw $e;
        }

        // AFTER the commit, never inside it. See note().
        $this->note($container, $branchId, 'branch.created', ['code' => $code, 'name' => $clean['name']]);

        return [
            'branchId'   => $branchId,
            'branchCode' => $code,
            'branchName' => $clean['name'],
            'syncKey'    => $syncKey,
        ];
    }

    public function reissueSyncKey(string $tenantId, string $branchId): array
    {
        $db        = $this->open($tenantId);
        $txn       = new TransactionManager($db);
        $container = $this->hospitalScope($db, $txn);

        /** @var BranchRepository $branches */
        $branches = $container->makeInScope(BranchRepository::class, HospitalScope::NAME);

        $branch = $branches->find($branchId);

        if ($branch === null) {
            throw new \DomainException('There is no such branch at this hospital.');
        }

        /** @var SequenceRepository $sequences */
        $sequences = $container->makeInScope(SequenceRepository::class, HospitalScope::NAME);

        $now     = new \DateTimeImmutable('now');
        $syncKey = bin2hex(random_bytes(32));

        $txn->begin();

        try {
            $rev   = $sequences->nextRevision($branchId, $now->format('Y-m-d H:i:s'));
            $stamp = WriteStamp::of($branchId, null, self::DEVICE, $now, $rev);

            // Only the digest changes. Replacing a key RETIRES the old one the
            // moment this commits, which is the point: the branch whose key
            // leaked stops being reachable with it, and the node is offline
            // until somebody types the new one in.
            $branches->update($branchId, ['sync_key_hash' => hash('sha256', $syncKey)], $stamp);

            $txn->commit();
        } catch (\Throwable $e) {
            $txn->rollback();

            throw $e;
        }

        $this->note($container, $branchId, 'branch.sync_key_issued', [
            'code' => (string) ($branch['code'] ?? ''),
            // The KEY is never recorded — only that one was issued. An audit
            // log that holds credentials is a credential store everybody with
            // the audit screen can read.
            'by'   => self::ACTOR,
        ]);

        return [
            'branchId'   => $branchId,
            'branchCode' => (string) ($branch['code'] ?? ''),
            'branchName' => (string) ($branch['name'] ?? ''),
            'syncKey'    => $syncKey,
        ];
    }

    /**
     * Write one line into the HOSPITAL's own audit log (3.4).
     *
     * ── WHY NOT INSIDE THE TRANSACTION ABOVE ────────────────────────────────
     * {@see AuditTrail} runs each line in a transaction of its own and reserves
     * its own revision, for a reason spelled out in that class: the underlying
     * `AuditRepository::record()` deliberately SWALLOWS its failures, so a
     * failed audit insert sharing the caller's transaction would poison it and
     * report success — rolling back the branch while telling the operator it
     * was created. By the time this is called the work has committed and is
     * safe, and `AuditTrail::record()` never throws, so a hospital whose log is
     * unhappy still gets its branch.
     *
     * The depth count makes this work: the caller's transaction has committed,
     * so the manager is back at zero and AuditTrail's own `begin()` opens a
     * real one rather than nesting.
     *
     * `branchId` is the NEW branch, not the hospital's first. The line belongs
     * to the thing it is about, and that is also what puts it in the pull of
     * the node that is about to come online.
     *
     * @param array<string, mixed> $details
     */
    private function note(ModuleContainer $container, string $branchId, string $action, array $details): void
    {
        try {
            /** @var AuditTrail $audit */
            $audit = $container->makeInScope(AuditTrail::class, HospitalScope::NAME);

            $audit->record(
                $branchId,
                null,
                self::ACTOR,
                $action,
                'branch',
                $branchId,
                $details,
                null,
                (new \DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
            );
        } catch (\Throwable) {
            // Same rule as AuditTrail's own: the log never breaks the work it
            // is a log of. The platform's audit trail has recorded this action
            // either way, and that is the one the operator is answerable to.
        }
    }

    /** The hospital's own connection, or a reason the caller can show. */
    private function open(string $tenantId): DatabasePort
    {
        try {
            return $this->connections->for($tenantId);
        } catch (\Throwable $e) {
            throw new \RuntimeException(
                "Could not open the hospital's database: {$e->getMessage()}",
                previous: $e,
            );
        }
    }

    /** @see HospitalScope — the pattern, and why the manager is the caller's. */
    private function hospitalScope(DatabasePort $db, TransactionManager $txn): ModuleContainer
    {
        return HospitalScope::build($this->core, $db, $txn, self::class);
    }
}
