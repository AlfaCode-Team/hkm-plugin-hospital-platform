<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;

/**
 * `users` (platform admins) and `platform_sessions` on the CENTRAL database.
 *
 * DatabasePort only — no hashing, no clock, no HTTP. Deciding whether a
 * password matches or a session has expired is the service's job; this reads
 * and writes rows.
 */
final readonly class PlatformSessionRepository
{
    public function __construct(private DatabasePort $central)
    {
    }

    /**
     * The platform-admin row for an email, or null.
     *
     * The `is_platform_admin` test is in the WHERE clause rather than checked
     * after the fetch, so an ordinary user's password hash is never even loaded
     * into this process by an email guess.
     *
     * @return array{user_id: string, username: string, email: string, password_hash: string}|null
     */
    public function findAdminByEmail(string $email): ?array
    {
        try {
            /** @var array{user_id: string, username: string, email: string, password_hash: string}|null $row */
            $row = $this->central->queryOne(
                'SELECT user_id, username, email, password_hash FROM users'
                . ' WHERE email = :email AND is_platform_admin = 1 AND deleted_at IS NULL',
                ['email' => $email],
            );

            return $row;
        } catch (\Throwable $e) {
            throw new RepositoryException(
                'Could not read the platform administrator.',
                layer: 'repository.platform_session',
                previous: $e,
            );
        }
    }

    /** @return array{user_id: string, username: string, email: string}|null */
    public function findAdminById(string $userId): ?array
    {
        try {
            /** @var array{user_id: string, username: string, email: string}|null $row */
            $row = $this->central->queryOne(
                'SELECT user_id, username, email FROM users'
                . ' WHERE user_id = :id AND is_platform_admin = 1 AND deleted_at IS NULL',
                ['id' => $userId],
            );

            return $row;
        } catch (\Throwable $e) {
            throw new RepositoryException(
                'Could not read the platform administrator.',
                layer: 'repository.platform_session',
                previous: $e,
            );
        }
    }

    public function openSession(
        string $userId,
        string $tokenHash,
        string $expiresAt,
        string $ip,
        string $userAgent,
    ): void {
        try {
            $this->central->execute(
                'INSERT INTO platform_sessions (user_id, token_hash, ip, user_agent, expires_at)'
                . ' VALUES (:uid, :hash, :ip, :ua, :exp)',
                [
                    'uid'  => $userId,
                    'hash' => $tokenHash,
                    'ip'   => $ip === '' ? null : $ip,
                    // The column is 191 wide and a User-Agent can exceed it.
                    // Truncating here beats a driver that either errors or
                    // silently clips depending on strict mode.
                    'ua'   => $userAgent === '' ? null : mb_substr($userAgent, 0, 191),
                    'exp'  => $expiresAt,
                ],
            );
        } catch (\Throwable $e) {
            throw new RepositoryException(
                'Could not open the platform session.',
                layer: 'repository.platform_session',
                previous: $e,
            );
        }
    }

    /**
     * A live session by token hash, or null when it is unknown, revoked or expired.
     *
     * Expiry is compared in SQL against a caller-supplied `now` rather than the
     * database's own clock: the central store may be SQLite or MySQL, their
     * now() spellings differ, and the service already holds an injectable
     * ClockPort that the tests can move.
     *
     * @return array{user_id: string}|null
     */
    public function liveSession(string $tokenHash, string $now): ?array
    {
        try {
            /** @var array{user_id: string}|null $row */
            $row = $this->central->queryOne(
                'SELECT user_id FROM platform_sessions'
                . ' WHERE token_hash = :hash AND revoked_at IS NULL AND expires_at > :now',
                ['hash' => $tokenHash, 'now' => $now],
            );

            return $row;
        } catch (\Throwable $e) {
            throw new RepositoryException(
                'Could not read the platform session.',
                layer: 'repository.platform_session',
                previous: $e,
            );
        }
    }

    public function touch(string $tokenHash, string $now): void
    {
        try {
            $this->central->execute(
                'UPDATE platform_sessions SET last_seen_at = :now WHERE token_hash = :hash',
                ['now' => $now, 'hash' => $tokenHash],
            );
        } catch (\Throwable) {
            // A failed "last seen" stamp must never fail the request it was
            // only annotating. The session itself was already verified.
        }
    }

    public function revoke(string $tokenHash, string $now): void
    {
        try {
            $this->central->execute(
                'UPDATE platform_sessions SET revoked_at = :now'
                . ' WHERE token_hash = :hash AND revoked_at IS NULL',
                ['now' => $now, 'hash' => $tokenHash],
            );
        } catch (\Throwable $e) {
            throw new RepositoryException(
                'Could not end the platform session.',
                layer: 'repository.platform_session',
                previous: $e,
            );
        }
    }

    /**
     * Every account that may sign in to the control plane.
     *
     * ────────────────────────────────────────────────────────────────────────
     * LAST-SEEN COMES FROM `auth_sessions`, NOT `platform_sessions`
     * ────────────────────────────────────────────────────────────────────────
     *
     * This module's own `platform_sessions` table still holds rows, and they
     * are now historical: sign-in moved to the Auth plugin, which writes
     * `auth_sessions`. Reading the old table here would report every operator
     * as last seen on the day the switch happened, and would report the ones
     * created since as never having signed in — a roster that is wrong in the
     * direction of "this account is unused", which is the direction that gets
     * an account left in place.
     *
     * The join is LEFT and the aggregate is wrapped, so an operator who has
     * never signed in is listed rather than dropped. That is the whole point:
     * an unused control-plane account is the one worth noticing.
     *
     * Falls back to the bare roster if `auth_sessions` cannot be read — the
     * list of who holds keys is worth showing even without the timestamps, and
     * a deployment that has not installed Auth should not get a 500 here.
     *
     * @return list<array{user_id: string, username: string, email: string, created_at: string, last_seen_at: ?string, live: int}>
     */
    public function admins(string $now): array
    {
        try {
            /** @var list<array{user_id: string, username: string, email: string, created_at: string, last_seen_at: ?string, live: int}> $rows */
            $rows = $this->central->query(
                'SELECT u.user_id, u.username, u.email, u.created_at,'
                . ' MAX(COALESCE(s.last_seen_at, s.created_at)) AS last_seen_at,'
                . ' SUM(CASE WHEN s.revoked_at IS NULL AND s.expires_at > :now THEN 1 ELSE 0 END) AS live'
                . ' FROM users u'
                . ' LEFT JOIN auth_sessions s ON s.user_id = u.user_id'
                . ' WHERE u.is_platform_admin = 1 AND u.deleted_at IS NULL'
                . ' GROUP BY u.user_id, u.username, u.email, u.created_at'
                . ' ORDER BY u.created_at ASC',
                ['now' => $now],
            );

            return $rows;
        } catch (\Throwable) {
            return $this->adminsWithoutSessions();
        }
    }

    /**
     * The roster with no session data — the fallback above, and nothing else.
     *
     * @return list<array{user_id: string, username: string, email: string, created_at: string, last_seen_at: ?string, live: int}>
     */
    private function adminsWithoutSessions(): array
    {
        try {
            $rows = $this->central->query(
                'SELECT user_id, username, email, created_at FROM users'
                . ' WHERE is_platform_admin = 1 AND deleted_at IS NULL'
                . ' ORDER BY created_at ASC',
            );
        } catch (\Throwable $e) {
            throw new RepositoryException(
                'Could not read the platform administrators.',
                layer: 'repository.platform_session',
                previous: $e,
            );
        }

        return array_values(array_map(
            static fn(array $row): array => [
                'user_id'      => (string) $row['user_id'],
                'username'     => (string) $row['username'],
                'email'        => (string) $row['email'],
                'created_at'   => (string) $row['created_at'],
                'last_seen_at' => null,
                'live'         => 0,
            ],
            $rows,
        ));
    }

    /** Mark every platform admin row so `platform:admin:add` can report the fleet's operators. */
    public function countAdmins(): int
    {
        try {
            $row = $this->central->queryOne(
                'SELECT COUNT(*) AS n FROM users WHERE is_platform_admin = 1 AND deleted_at IS NULL',
            );

            return (int) ($row['n'] ?? 0);
        } catch (\Throwable $e) {
            throw new RepositoryException(
                'Could not count platform administrators.',
                layer: 'repository.platform_session',
                previous: $e,
            );
        }
    }
}
