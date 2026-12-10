<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HashingPort;
use Plugins\HospitalPlatform\API\Contracts\PlatformAuthContract;
use Plugins\HospitalPlatform\Domain\Operator;
use Plugins\HospitalPlatform\Domain\PlatformAdmin;
use Plugins\HospitalPlatform\Infrastructure\Persistence\PlatformSessionRepository;

/**
 * Sign-in for the control plane.
 *
 * Deliberately small: email + password + an opaque cookie token. No remember-me
 * (a fleet-wide provisioning session should expire), no password reset by mail
 * (there is no mail path on this host, and a reset link that provisions
 * databases is worth more to an attacker than it saves an operator), no
 * self-signup.
 */
final readonly class PlatformAuth implements PlatformAuthContract
{
    /** 12 hours. Long enough for a working day, short enough to matter. */
    private const int LIFETIME = 43200;

    public function __construct(
        private PlatformSessionRepository $repository,
        private HashingPort $hasher,
        private ClockPort $clock,
    ) {
    }

    public function signIn(string $email, string $password, string $ip, string $userAgent): ?string
    {
        $email = strtolower(trim($email));

        if ($email === '' || $password === '') {
            return null;
        }

        $admin = $this->repository->findAdminByEmail($email);

        // Verify a hash even when there is no such user, so the response time
        // does not separate "no account" from "wrong password". The constant is
        // a real Argon2id hash of a value nothing knows, not a placeholder:
        // password_verify() returns immediately on a malformed hash, which
        // would reintroduce exactly the timing difference it is here to remove.
        if ($admin === null) {
            $this->hasher->check($password, self::decoyHash());

            return null;
        }

        if (!$this->hasher->check($password, $admin['password_hash'])) {
            return null;
        }

        // 32 bytes of entropy, URL-safe so it survives a cookie round trip
        // without encoding games.
        $raw  = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now  = $this->clock->now();

        $this->repository->openSession(
            $admin['user_id'],
            self::fingerprint($raw),
            $now->modify('+' . self::LIFETIME . ' seconds')->format('Y-m-d H:i:s'),
            $ip,
            $userAgent,
        );

        return $raw;
    }

    public function authenticate(string $token): ?PlatformAdmin
    {
        if ($token === '') {
            return null;
        }

        $hash = self::fingerprint($token);
        $now  = $this->clock->now()->format('Y-m-d H:i:s');

        $session = $this->repository->liveSession($hash, $now);

        if ($session === null) {
            return null;
        }

        $admin = $this->repository->findAdminById($session['user_id']);

        // The row exists but the user is no longer a platform admin (or was
        // soft-deleted). The session must stop working the moment that is true,
        // not when it expires — otherwise revoking the flag leaves up to twelve
        // hours of provisioning rights behind it.
        if ($admin === null) {
            $this->repository->revoke($hash, $now);

            return null;
        }

        $this->repository->touch($hash, $now);

        return new PlatformAdmin($admin['user_id'], $admin['username'], $admin['email']);
    }

    public function byUserId(string $userId): ?PlatformAdmin
    {
        if ($userId === '') {
            return null;
        }

        // No session table, no token, no `touch()`: the Auth plugin's
        // `auth_sessions` row is the session, and it has already been verified
        // by the time a request reaches here. All this adds is the one question
        // that table cannot answer — may this person operate the control plane.
        $admin = $this->repository->findAdminById($userId);

        return $admin === null
            ? null
            : new PlatformAdmin($admin['user_id'], $admin['username'], $admin['email']);
    }

    public function signOut(string $token): void
    {
        if ($token === '') {
            return;
        }

        $this->repository->revoke(
            self::fingerprint($token),
            $this->clock->now()->format('Y-m-d H:i:s'),
        );
    }

    /** @return list<Operator> */
    public function operators(): array
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');

        return array_values(array_map(
            static fn(array $row): Operator => new Operator(
                userId:       (string) $row['user_id'],
                username:     (string) $row['username'],
                email:        (string) $row['email'],
                createdAt:    (string) $row['created_at'],
                // '' rather than null for "never": the domain object says
                // `neverSignedIn()` and a template asking that question should
                // not also have to know about null.
                lastSeenAt:   (string) ($row['last_seen_at'] ?? ''),
                liveSessions: (int) ($row['live'] ?? 0),
            ),
            $this->repository->admins($now),
        ));
    }

    /**
     * What is stored and what is compared: SHA-256 of the raw token.
     *
     * Not a password hash. The token is 256 bits of CSPRNG output, so there is
     * nothing to brute-force and the per-request cost of Argon2 would buy
     * nothing; the hash is here so that a database read-out cannot be replayed
     * as a cookie.
     */
    private static function fingerprint(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * A real bcrypt hash, so the no-such-user path does the same work as the
     * wrong-password path.
     *
     * The COST must track HASH_BCRYPT_COST (default 12, set in
     * app/bootstrap/app.php). It is written out rather than computed because
     * computing one would cost a second hash on the very path it exists to
     * keep cheap. A stale cost here only narrows the timing gap; a malformed
     * hash would reopen it completely, since password_verify() rejects one of
     * those in microseconds.
     */
    private static function decoyHash(): string
    {
        return '$2y$12$mRcCmuokTWqwMp8Em2jvLOp8fStCdfu8mDttuW9gxE6.OLfBlHzfS';
    }
}
