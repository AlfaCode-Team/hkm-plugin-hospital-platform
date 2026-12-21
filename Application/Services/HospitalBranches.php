<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Container\CoreContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Container\ModuleContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\BranchRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Provider as HospitalProvider;
use Plugins\HospitalPlatform\API\Contracts\HospitalBranchesContract;
use Plugins\Tenancy\API\Contracts\TenantConnectionResolverContract;

/**
 * {@see HospitalBranchesContract} — a hospital's branches, from outside it.
 *
 * The shape is {@see HospitalOpening}'s and deliberately so: open the tenant's
 * database through the Tenancy resolver, build a `hospital.operations` scope on
 * that connection, and write through the hospital's OWN repositories. Writing
 * `hms_branches` with hand-rolled SQL from here would be a second definition of
 * what a branch row is, and the first thing it would get wrong is the sync tail
 * — `rev`, `device_id` and the revision claim below.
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
        $branches = $container->makeInScope(BranchRepository::class, 'hospital.operations');

        // activeOnly: false — a closed branch is exactly what an operator is
        // looking for when they ask why a node stopped syncing, and hiding it
        // would also let its code be "available" to a new branch, minting
        // numbers that collide with the ones it already printed.
        return $branches->all(activeOnly: false);
    }

    public function add(string $tenantId, array $branch): array
    {
        $code    = strtoupper(trim((string) ($branch['code'] ?? '')));
        $name    = trim((string) ($branch['name'] ?? ''));
        $address = trim((string) ($branch['address'] ?? ''));
        $phone   = trim((string) ($branch['phone'] ?? ''));

        // 2 to 8, matching the hospital console's own rule rather than
        // HospitalOpening's 1 to 8. A one-character prefix is legal on the
        // FIRST branch because a single-branch hospital has nothing to collide
        // with and some already exist; a second branch is being added next to
        // numbers that are already printed, and "D" beside "DM" is the pair a
        // person misreads off a receipt.
        if (preg_match('/^[A-Z0-9]{2,8}$/', $code) !== 1) {
            throw new \DomainException(
                "Invalid branch code [{$code}] — 2 to 8 upper-case letters or digits. "
                . 'It prefixes every number this branch prints, so it cannot be changed later.',
            );
        }

        if ($name === '') {
            throw new \DomainException('Give the branch a name — it is what staff pick it by.');
        }

        // Against the column widths in the tenant template (`hms_branches`:
        // name 160, address 255, phone 40), because the console form's
        // maxLength is a courtesy to a browser and this method is an HTTP
        // endpoint. Left to the driver, an over-long value is a
        // RepositoryException — critical severity, served as "An internal
        // error occurred" — and on SQLite it is not an error at all: the
        // column accepts the whole string, and the first thing that is too
        // narrow for it is the receipt it gets printed on.
        foreach ([['name', $name, 160], ['address', $address, 255], ['phone', $phone, 40]] as [$field, $value, $max]) {
            if (mb_strlen($value) > $max) {
                throw new \DomainException(
                    "The branch {$field} is too long — {$max} characters at most, and this is "
                    . mb_strlen($value) . '.',
                );
            }
        }

        $db        = $this->open($tenantId);
        $txn       = new TransactionManager($db);
        $container = $this->hospitalScope($db, $txn);

        /** @var BranchRepository $branches */
        $branches = $container->makeInScope(BranchRepository::class, 'hospital.operations');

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

        // Revision 1 is claimed for the new branch the way HospitalOpening
        // claims it: each branch counts its own revisions from 1, so without
        // this the branch row and the node's first write would both believe
        // they are revision 1 and a peer reading `rev > 0` would be served one
        // of them and never the other.
        $stamp = WriteStamp::of($branchId, null, self::DEVICE, $now, 1);

        /** @var SequenceRepository $sequences */
        $sequences = $container->makeInScope(SequenceRepository::class, 'hospital.operations');

        // ONE transaction, because these are two writes that are only correct
        // together — and because the second is WRITTEN for a caller that holds
        // one: SequenceRepository::nextRevision() says a concurrent creator
        // "loses on the unique index and the caller's transaction rolls back",
        // which is only true if there is a transaction to roll back.
        //
        // Without it, a failure between the two leaves a branch row stamped
        // rev 1 with no `hms_sync_state` row and a sync key the operator has
        // already read off the screen. The node's first write then claims
        // revision 1 a second time — precisely the collision the claim below
        // exists to prevent, arrived at by the code that prevents it.
        $txn->begin();

        try {
            $branches->insert([
                'id'            => $branchId,
                'code'          => $code,
                'name'          => $name,
                'address'       => $address === '' ? null : $address,
                'phone'         => $phone === '' ? null : $phone,
                'is_active'     => 1,
                // The DIGEST, never the key — the row is readable by anyone who
                // can read the database, and the key is what authenticates a
                // node to this cloud.
                'sync_key_hash' => hash('sha256', $syncKey),
            ], $stamp);

            $sequences->nextRevision($branchId, $now->format('Y-m-d H:i:s'));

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

        return [
            'branchId'   => $branchId,
            'branchCode' => $code,
            'branchName' => $name,
            'syncKey'    => $syncKey,
        ];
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

    /**
     * A `hospital.operations` scope on ONE hospital's connection.
     *
     * The assertion is {@see HospitalOpening::hospitalScope()}'s, for the same
     * reason: nothing in the kernel binds CoreContainer::class, so a caller who
     * got one by plain autowiring holds an empty container, and every line after
     * this would appear to work and then fail inside a provider on a missing
     * port. `Provider::boot()` binds the real one.
     */
    private function hospitalScope(DatabasePort $db, TransactionManager $txn): ModuleContainer
    {
        if (!$this->core->has(DatabasePort::class)) {
            throw new \RuntimeException(
                'HospitalBranches was given a CoreContainer that resolves no DatabasePort, '
                . 'which means it is an autowired empty container and not the application\'s. '
                . 'See HospitalPlatform\Provider::boot().',
            );
        }

        $container = new ModuleContainer($this->core);
        $container->setScope('hospital.operations');
        $container->instance(DatabasePort::class, $db);
        // The caller's own manager, not a second one built here: `add()` opens
        // a transaction on it, and the repositories resolved out of this
        // container have to be counting the same depth.
        $container->instance(TransactionManager::class, $txn);

        (new HospitalProvider())->register($container);

        return $container;
    }
}
