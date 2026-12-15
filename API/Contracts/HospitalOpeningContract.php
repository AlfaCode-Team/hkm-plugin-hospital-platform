<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\API\Contracts;

/**
 * Give a provisioned hospital its first branch and its owner.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY THIS IS A CONTRACT AND NOT JUST A COMMAND
 * ────────────────────────────────────────────────────────────────────────────
 *
 * It used to be neither — it was the body of `hospital:open`, and a terminal
 * was the only way to reach it. That was a deliberate choice at the time and
 * the reasoning is worth keeping: provisioning a database can be automated, but
 * MINTING A CREDENTIAL should be an act a person performs and sees the result
 * of.
 *
 * What changed is that a person pressing a button in the control-plane console,
 * signed in as a platform administrator and recorded in the audit trail, is
 * also an act a person performs — and is a better record of it than a shell
 * history on somebody's laptop. So the logic moved here, and both callers use
 * it: the command for the machine with no browser, the console for everyone
 * else. Two copies of this would be two chances to get the revision claim or
 * the owner's role wrong.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * IT OPENS A HOSPITAL ONCE
 * ────────────────────────────────────────────────────────────────────────────
 *
 * {@see open()} refuses a hospital that already has users. Two owners and two
 * "main" branches is not a duplicate row to clean up later: patient numbers are
 * minted per branch code, so a second branch sharing a code mints numbers that
 * collide with ones already printed and handed to patients.
 *
 * Afterwards, staff are added from inside the hospital's own console, where the
 * audit log records which signed-in person created the account.
 */
interface HospitalOpeningContract
{
    /**
     * The owner is mailed a one-time link and chooses their own password.
     * Requires an address, and a MailPort the caller can actually send with.
     */
    public const string CREDENTIAL_LINK = 'link';

    /**
     * A password is generated and returned ONCE, for the opener to hand over.
     * The original behaviour, and still the right one where mail is unreliable
     * or the owner is standing next to you.
     */
    public const string CREDENTIAL_PASSWORD = 'password';

    /**
     * Create the first branch and the owner account.
     *
     * @param array{
     *     username?: string,
     *     full_name?: string,
     *     email?: string,
     *     phone?: string,
     *     credential?: self::CREDENTIAL_*
     * } $owner
     *
     * @return array{
     *     tenantId: string,
     *     branchId: string,
     *     branchCode: string,
     *     branchName: string,
     *     userId: string,
     *     username: string,
     *     email: ?string,
     *     password: ?string,
     *     token: ?string,
     *     expiresAt: ?string
     * }
     *     `password` is set only for CREDENTIAL_PASSWORD and `token` only for
     *     CREDENTIAL_LINK. Both are returned exactly once and neither can be
     *     recovered afterwards — the row holds a hash of each.
     *
     * @throws \DomainException  unknown hospital, a branch code that is not
     *                           1-8 upper-case characters, an unusable address,
     *                           or a hospital that is already open
     * @throws \RuntimeException the hospital's database could not be opened
     */
    public function open(string $slug, string $branchName, string $branchCode, array $owner = []): array;

    /**
     * Has this hospital been opened already — does it have any user at all?
     *
     * A READ, and the reason it exists is the console: {@see open()} refuses an
     * already-open hospital, and a form that is only ever going to be refused
     * should not be on the screen. Without this the control plane had no way to
     * tell an unopened hospital from a working one, because the registry row
     * looks identical either way — the difference lives in the hospital's own
     * database.
     *
     * Never throws. `null` means the question could not be answered: no such
     * hospital, a database that would not open, or no `hms_users` table yet
     * because the clinical template has never been migrated. The caller shows
     * that as "could not tell" rather than as either answer, since guessing
     * `false` would offer to open a hospital whose owner may already exist and
     * guessing `true` would hide the only form that fixes it.
     */
    public function isOpen(string $slug): ?bool;
}
