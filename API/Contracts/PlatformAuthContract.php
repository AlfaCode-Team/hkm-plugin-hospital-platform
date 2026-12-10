<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\API\Contracts;

use Plugins\HospitalPlatform\Domain\Operator;
use Plugins\HospitalPlatform\Domain\PlatformAdmin;

/**
 * Who is operating the control plane.
 *
 * A platform administrator is a central `users` row with `is_platform_admin`
 * set. There is no self-signup and no invitation flow on purpose: the first
 * one is minted at a terminal with `platform:admin:add`, because a page that
 * can create the account that can create hospitals is the whole fence with a
 * gate in it.
 */
interface PlatformAuthContract
{
    /**
     * Verify an email and password and open a session.
     *
     * Returns the RAW session token to put in the cookie — the only moment it
     * exists, since only its hash is stored. Null means "no", with no
     * distinction between an unknown email, a wrong password and a user who is
     * not a platform admin: telling them apart tells an attacker which emails
     * are worth guessing at.
     */
    public function signIn(string $email, string $password, string $ip, string $userAgent): ?string;

    /** The administrator a raw token belongs to, or null if it is unknown, revoked or expired. */
    public function authenticate(string $token): ?PlatformAdmin;

    /**
     * The administrator a SIGNED-IN user id belongs to, or null when that user
     * is not a platform admin (or is soft-deleted).
     *
     * This is the gate for the console now that the Auth plugin owns the
     * session: `SessionAuthStage` proves WHO the visitor is and puts it on
     * `Request::identity()`, and this answers the separate question of whether
     * that person may operate the control plane.
     *
     * The two must stay separate. Authentication is the Auth plugin's; the
     * authorization lives in `users.is_platform_admin`, and NOT in Casbin:
     * `casbin_rule` is empty on the central connection on purpose, so
     * `Identity::$roles` and `$permissions` both arrive empty here and are not
     * evidence of anything. Trusting them would mean every authenticated user
     * in the central `users` table could reach the provisioner.
     *
     * Re-read on EVERY request rather than cached into the session: revoking
     * the flag has to take effect at once, not whenever the session expires.
     */
    public function byUserId(string $userId): ?PlatformAdmin;

    /** End one session. Idempotent — an unknown token is not an error. */
    /**
     * Everyone who may sign in to the control plane, oldest account first.
     *
     * A READ of the roster, not a grant: nothing here creates or revokes an
     * operator. Creating one is `platform:admin:add` at a terminal, because it
     * sets a password, and a page that can mint an account which can provision
     * databases is a larger thing than a page that lists them.
     *
     * @return list<Operator>
     */
    public function operators(): array;

    public function signOut(string $token): void;
}
