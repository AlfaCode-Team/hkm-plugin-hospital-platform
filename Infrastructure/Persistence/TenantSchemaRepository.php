<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;

/**
 * Reads LetMigrate's ledger inside ONE hospital's database.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * THE PORT ARRIVES PER CALL, NOT IN THE CONSTRUCTOR
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Every other repository in this module is constructed with the CENTRAL
 * DatabasePort and reads one database for its whole life. This one is asked
 * about a different database on every call, so the connection is an argument.
 *
 * That keeps the layer rule intact: a repository may talk to a DatabasePort and
 * nothing else. Resolving a tenant id INTO a port is Tenancy's published job
 * and belongs a layer up, in the service — if this class held the resolver it
 * would be deciding which database to open, which is not a repository's
 * decision to make.
 *
 * It owns no table here either. `let_migrations` is LetMigrate's, written by
 * the migration engine; this only reads it, and must never write it — the
 * engine's own batch and ordering semantics live in that write.
 */
final readonly class TenantSchemaRepository
{
    /**
     * Every migration filename this database records as applied.
     *
     * Names, not a count. A count cannot tell "eight behind" from "eight
     * applied that the template no longer ships", and those need opposite
     * actions. Stored without the `.php` suffix, which is what the engine
     * writes — confirmed against a live ledger, not assumed.
     *
     * @return list<string>
     */
    public function appliedMigrations(DatabasePort $hospital): array
    {
        try {
            $rows = $hospital->query('SELECT migration FROM let_migrations');
        } catch (\Throwable $e) {
            throw new RepositoryException(
                'Could not read the migration ledger.',
                layer: 'repository.hospital_schema',
                previous: $e,
            );
        }

        return array_values(array_map(
            static fn(array $row): string => (string) $row['migration'],
            $rows,
        ));
    }
}
