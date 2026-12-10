<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\HospitalPlatform\Domain\Hospital;

/**
 * Reads the Tenancy plugin's central registry: which hospitals exist, and
 * which hostnames reach them.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * THIS REPOSITORY DOES NOT OWN ITS TABLES, AND THAT IS DELIBERATE
 * ────────────────────────────────────────────────────────────────────────────
 *
 * `tenants` and `tenant_hosts` are the Tenancy plugin's, created by its central
 * migrations. This module ships no migration of its own and must never add a
 * column here — a second owner of one table is how two deployments end up with
 * the same table at two different shapes.
 *
 * It reads them because the alternative is worse: a parallel `hospitals` table
 * mirroring the registry would need keeping in step with it, and the first time
 * it drifted the control plane would confidently list a hospital that routing
 * could not reach.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * IT MUST RUN ON THE CENTRAL CONNECTION
 * ────────────────────────────────────────────────────────────────────────────
 *
 * On a tenant-scoped request the DatabasePort is the HOSPITAL's database, which
 * has no `tenants` table — and Tenancy's own scope guard refuses the query
 * before SQL is reached. So every route that resolves this repository is
 * declared on a CENTRAL domain (see proj.json), and the CLI path is central by
 * definition: no request, no tenant stage.
 */
final readonly class HospitalRegistryRepository
{
    public function __construct(
        private DatabasePort $db,
    ) {
    }

    /** @return list<Hospital> */
    public function all(): array
    {
        try {
            $rows = $this->db->query(
                'SELECT tenant_id, name, slug, db_driver, db_name, status, schema_version'
                . ' FROM tenants WHERE deleted_at IS NULL ORDER BY created_at DESC, id DESC',
            );

            $hosts = $this->hostsByTenant();
        } catch (\Throwable $e) {
            throw new RepositoryException(
                'Could not read the hospital registry.',
                layer: 'repository.hospital_platform',
                previous: $e,
            );
        }

        return array_map(
            fn(array $row): Hospital => $this->hydrate($row, $hosts[(string) $row['tenant_id']] ?? []),
            $rows,
        );
    }

    public function bySlug(string $slug): ?Hospital
    {
        try {
            $row = $this->db->queryOne(
                'SELECT tenant_id, name, slug, db_driver, db_name, status, schema_version'
                . ' FROM tenants WHERE slug = :slug AND deleted_at IS NULL',
                ['slug' => $slug],
            );
        } catch (\Throwable $e) {
            throw new RepositoryException(
                "Could not read the hospital [{$slug}].",
                layer: 'repository.hospital_platform',
                context: ['slug' => $slug],
                previous: $e,
            );
        }

        if ($row === null) {
            return null;
        }

        return $this->hydrate($row, $this->hostsFor((string) $row['tenant_id']));
    }

    /**
     * The same row by tenant id.
     *
     * Beside `bySlug()` rather than replacing it, because the two are reached
     * from different directions and neither is derivable from the other without
     * a query: a URL carries the slug (it is the readable, typeable name), while
     * every write path — host registration, migration — carries the tenant id,
     * which is what the registry's own foreign keys use.
     */
    public function byTenantId(string $tenantId): ?Hospital
    {
        try {
            $row = $this->db->queryOne(
                'SELECT tenant_id, name, slug, db_driver, db_name, status, schema_version'
                . ' FROM tenants WHERE tenant_id = :id AND deleted_at IS NULL',
                ['id' => $tenantId],
            );
        } catch (\Throwable $e) {
            throw new RepositoryException(
                'Could not read the hospital.',
                layer: 'repository.hospital_platform',
                context: ['tenantId' => $tenantId],
                previous: $e,
            );
        }

        if ($row === null) {
            return null;
        }

        return $this->hydrate($row, $this->hostsFor((string) $row['tenant_id']));
    }

    /**
     * Every VERIFIED hostname, grouped by tenant.
     *
     * Verified only — a pending host is one nobody has proved ownership of, and
     * Tenancy's resolver will not route to it. Listing it here would report a
     * hospital as reachable when every request to it 404s.
     *
     * @return array<string, list<string>>
     */
    private function hostsByTenant(): array
    {
        $rows = $this->db->query(
            'SELECT tenant_id, hostname FROM tenant_hosts'
            . ' WHERE status = 1 AND deleted_at IS NULL ORDER BY is_primary DESC, hostname ASC',
        );

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(string) $row['tenant_id']][] = (string) $row['hostname'];
        }

        return $grouped;
    }

    /** @return list<string> */
    private function hostsFor(string $tenantId): array
    {
        $rows = $this->db->query(
            'SELECT hostname FROM tenant_hosts'
            . ' WHERE tenant_id = :id AND status = 1 AND deleted_at IS NULL'
            . ' ORDER BY is_primary DESC, hostname ASC',
            ['id' => $tenantId],
        );

        return array_map(static fn(array $r): string => (string) $r['hostname'], $rows);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $hosts
     */
    private function hydrate(array $row, array $hosts): Hospital
    {
        return new Hospital(
            tenantId:      (string) $row['tenant_id'],
            name:          (string) $row['name'],
            slug:          (string) $row['slug'],
            driver:        (string) $row['db_driver'],
            database:      (string) $row['db_name'],
            status:        (int) $row['status'],
            schemaVersion: (int) $row['schema_version'],
            hosts:         $hosts,
        );
    }
}
