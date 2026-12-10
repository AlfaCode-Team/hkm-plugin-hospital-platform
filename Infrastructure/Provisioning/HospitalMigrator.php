<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Infrastructure\Provisioning;

use AlfaCode\LetMigrate\MigrationServiceFactory;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\EncryptionPort;

/**
 * Applies the clinical template's pending migrations to ONE existing hospital.
 *
 * The sibling of [[HospitalProvisioner]], which applies that same template to a
 * brand-new database. Both live here, beside each other, because both drive
 * LetMigrate directly — the one place in this module allowed to, for the same
 * reason a Gateway is the only place allowed to hold a vendor SDK.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * IT MIRRORS Tenancy's `tenants:migrate`, DELIBERATELY AND EXACTLY
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Same factory, same `install()`-if-absent, same `run()`, and the same
 * `schema_version = previous + 1` stamp afterwards. Read out of
 * `MigrateTenantsCommand::migrateOne()` rather than guessed at, because the two
 * paths write the same column on the same rows: a console that stamped it
 * differently would make the fleet's version numbers mean one thing for
 * hospitals migrated in a browser and another for hospitals migrated at a
 * terminal, with nothing to say which was which.
 *
 * What it does NOT mirror is that command's fleet loop or its project-scoping.
 * This takes one tenant id, because the thing the console offers is a button on
 * one hospital's page, and "migrate everything" from a web request is a
 * different decision with a different blast radius.
 */
final readonly class HospitalMigrator
{
    /** `tenants.status` — mirrors Tenancy's enum. */
    private const int STATUS_ACTIVE = 1;

    public function __construct(
        private DatabasePort $central,
        private EncryptionPort $crypto,
    ) {
    }

    /**
     * Run every pending template migration. Returns how many ran.
     *
     * Zero is a SUCCESS: it means the hospital was already current. Reporting
     * that as a failure would have an operator press the button again.
     *
     * @throws \DomainException  unknown or non-active hospital
     * @throws \RuntimeException the migration failed
     */
    public function migrate(string $tenantId, string $templatePath): int
    {
        $row = $this->central->queryOne(
            'SELECT tenant_id, name, status, schema_version, db_driver, db_host, db_port,'
            . ' db_name, db_username, db_password_enc'
            . ' FROM tenants WHERE tenant_id = :id AND deleted_at IS NULL',
            ['id' => $tenantId],
        );

        if ($row === null) {
            throw new \DomainException('No such hospital.');
        }

        // Refused rather than attempted. A suspended hospital was taken out of
        // service by someone, and a provisioning one has a schema half-applied
        // by a run that is possibly still going — writing DDL into either from
        // here is how two writers end up in one ledger.
        if ((int) $row['status'] !== self::STATUS_ACTIVE) {
            throw new \DomainException(
                'Only an active hospital can be migrated — this one is not serving.',
            );
        }

        if (!is_dir($templatePath)) {
            throw new \RuntimeException(
                "No clinical schema template at [{$templatePath}] — the Hospital plugin is not installed.",
            );
        }

        $service = MigrationServiceFactory::fromConfig([
            'driver'        => (string) $row['db_driver'],
            'host'          => (string) $row['db_host'],
            'port'          => (int) $row['db_port'],
            'database'      => (string) $row['db_name'],
            'username'      => (string) $row['db_username'],
            // decryptString() unconditionally, exactly as the resolver and
            // `tenants:migrate` do — the column is always ciphertext, even when
            // the password it holds is empty.
            'password'      => $this->crypto->decryptString((string) $row['db_password_enc']),
            'paths'         => [$templatePath],
            'transactional' => true,
        ]);

        try {
            if (!$service->isInstalled()) {
                $service->install();
            }

            if ($service->pending() === []) {
                return 0;
            }

            $applied = $service->run()->appliedCount();
        } catch (\Throwable $e) {
            throw new \RuntimeException($e->getMessage(), previous: $e);
        }

        // Stamped only after the run succeeded. A version recorded for
        // migrations that did not land is worse than no version: it is the one
        // number an operator would trust to decide they need not look.
        $this->central->execute(
            'UPDATE tenants SET schema_version = :v WHERE tenant_id = :id',
            ['v' => (int) $row['schema_version'] + 1, 'id' => $tenantId],
        );

        return $applied;
    }
}
