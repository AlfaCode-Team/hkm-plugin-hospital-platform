<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Domain;

/**
 * The person operating the control plane, as the console needs to show them.
 *
 * Carries no password hash and no token. A value object that reaches a template
 * should hold nothing that would matter if it were printed by accident.
 */
final readonly class PlatformAdmin
{
    public function __construct(
        public string $userId,
        public string $username,
        public string $email,
    ) {
    }

    /** What the footer shows. Falls back to the email when no username was set. */
    public function label(): string
    {
        return $this->username !== '' ? $this->username : $this->email;
    }
}
