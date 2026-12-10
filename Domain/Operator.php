<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Domain;

/**
 * DOMAIN LAYER — someone who can sign in to the control plane.
 *
 * Carries no password hash and no token, for the same reason
 * [[PlatformAdmin]] does not: a value object that reaches a template should
 * hold nothing that would matter if it were printed by accident.
 *
 * `PlatformAdmin` answers "who is operating this request". This answers "who
 * COULD" — the roster, which until now existed nowhere but the `users` table.
 * Separate objects because the roster needs fields the footer must never grow
 * (when the account was made, when it was last used) and the footer needs to
 * stay cheap enough to build on every request.
 */
final readonly class Operator
{
    public function __construct(
        public string $userId,
        public string $username,
        public string $email,
        public string $createdAt,
        /** Last time a session of theirs was seen, or '' if never signed in. */
        public string $lastSeenAt,
        /** Live, unrevoked, unexpired sessions. */
        public int $liveSessions,
    ) {
    }

    public function label(): string
    {
        return $this->username !== '' ? $this->username : $this->email;
    }

    /**
     * An account that has never been used.
     *
     * Worth showing: on this deployment it is how you tell the operator you
     * created for yourself from the one a test left behind.
     */
    public function neverSignedIn(): bool
    {
        return $this->lastSeenAt === '';
    }
}
