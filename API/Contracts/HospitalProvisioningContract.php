<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\API\Contracts;

/**
 * Bring a hospital into existence from something other than a terminal.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY THIS IS A SEPARATE CONTRACT
 * ────────────────────────────────────────────────────────────────────────────
 *
 * `HospitalDirectoryContract` is read-only, and its docblock says why: adding
 * a `create()` there would hand provisioning to every module that names
 * `hospital.platform` in its requires[], for the sake of a listing page.
 *
 * That reasoning holds. It just does not forbid provisioning from a web
 * request — it forbids provisioning being a side door on the READING contract.
 * So this is its own contract, which a consumer has to ask for by name, and
 * which exists for exactly one caller: the control-plane console, behind a
 * platform-admin session.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHAT THE CALLER STILL OWES
 * ────────────────────────────────────────────────────────────────────────────
 *
 * This contract authenticates nothing and authorises nothing. Resolving it
 * does not mean the request may use it. The caller must already have
 * established a platform-admin session — binding it publicly makes it
 * reachable, not permitted.
 */
interface HospitalProvisioningContract
{
    /**
     * Create the hospital's database, apply the clinical schema, and register it.
     *
     * SQLite is the only driver this creates a database FOR. On every other
     * driver the database must already exist and the credentials must already
     * be granted — this connects to it and refuses with the SQL to run if it
     * cannot, because a web process that can CREATE DATABASE and GRANT is a
     * far larger blast radius than one that can serve a hospital.
     *
     * @param  array{driver: string, database?: string, host?: string, port?: int, username?: string, password?: string} $connection
     * @return array{tenantId: string, applied: int, database: string}
     *
     * @throws \DomainException  the inputs are not usable (bad slug, taken slug, unknown driver)
     * @throws \RuntimeException provisioning failed; nothing was left behind
     */
    public function provision(string $name, string $slug, array $connection): array;

    /**
     * Register the hostname a hospital answers on, force-verified.
     *
     * Separate from provision() because the two fail independently: a hospital
     * with no host is reachable by nobody and harmless, while a host pointed at
     * a hospital that does not exist is a 404 that looks exactly like a DNS
     * mistake. Provision first, name it second.
     *
     * @throws \DomainException on an unusable or already-claimed hostname
     */
    public function registerHost(string $tenantId, string $hostname): void;
}
