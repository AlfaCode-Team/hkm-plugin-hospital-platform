<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\API\Contracts;

/**
 * The branches of one hospital, read and created from the CONTROL PLANE.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY THIS IS NOT THE HOSPITAL'S OWN JOB
 * ────────────────────────────────────────────────────────────────────────────
 *
 * The hospital's console can already edit a branch and re-issue its key, and
 * for a while it could create one too: `POST /api/hms/admin/branches`, refused
 * by {@see \Plugins\Hospital\Application\Services\AdminService::createBranch()}
 * for anybody but the Owner. That rule was correct as far as it went and is not
 * the rule the deployment wanted.
 *
 * A branch is not a preference. It is a database's worth of new patient
 * numbers, a second till, a machine that will be installed somewhere and given
 * a credential to this cloud — and, on this product, a unit the hospital is
 * billed for. An Owner adding one is an Owner deciding what the operator of the
 * cloud has to support and invoice, which is a decision the cloud takes.
 *
 * So creating one moved here, where it is done by a platform administrator who
 * is signed in to the control plane and recorded in `platform_audit`. The
 * hospital keeps everything that is genuinely its own: renaming a branch,
 * changing its phone and address, closing it, and re-issuing a key its server
 * has lost.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * IT IS NOT THE PATH FOR THE *FIRST* BRANCH
 * ────────────────────────────────────────────────────────────────────────────
 *
 * {@see add()} refuses a hospital that has no branches at all and says to open
 * it instead. The first branch arrives with the owner account that can sign in
 * to look at it, and that pairing is {@see HospitalOpeningContract::open()}'s —
 * one path, one revision claim, one set of rules about colliding branch codes.
 * A second way to make the first branch is a second chance to get those wrong.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * THE SYNC KEY IS MINTED HERE, AND SHOWN ONCE
 * ────────────────────────────────────────────────────────────────────────────
 *
 * A branch exists so that a node can be installed at it, and the Windows
 * installer asks for three things: `HMS_BRANCH_ID`, `HMS_BRANCH_CODE` and
 * `HMS_SYNC_KEY`. Creating a branch and issuing its first key were two separate
 * acts on two screens, which meant every real installation needed both and the
 * person doing it had to know that. {@see add()} does both and returns all
 * three together.
 *
 * Only the DIGEST is stored, exactly as for a session token and for the same
 * reason: a copy of the registry must not be a set of working credentials. The
 * key is therefore returned exactly once and cannot be read back. Losing it
 * means minting another, and {@see reissueSyncKey()} is how.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * AND IT CAN BE REPLACED FROM HERE TOO
 * ────────────────────────────────────────────────────────────────────────────
 *
 * The hospital's Owner can re-issue a branch's key from their own console, and
 * that is the ordinary route: they are the ones who know their node has lost
 * it. For a while it was the ONLY route, which left support able to create a
 * branch with a key and unable to replace one — and the case where a key has
 * to be replaced is disproportionately the case where the Owner cannot do it:
 * the key leaked, the node was stolen, or the Owner is locked out of the very
 * console the re-issue lives in.
 *
 * So {@see reissueSyncKey()} exists, with the same audit trail as every other
 * act here, and with a line written into the HOSPITAL's own log as well so the
 * Owner can see that support replaced it and when.
 */
interface HospitalBranchesContract
{
    /**
     * Every branch this hospital has, open and closed, newest code last.
     *
     * Never carries `sync_key_hash` — the repository strips it and reports
     * `has_sync_key` instead, which is the only part a screen needs: whether a
     * node could authenticate as this branch at all.
     *
     * @return list<array<string, mixed>>
     *
     * @throws \RuntimeException the hospital's database could not be opened
     */
    public function forHospital(string $tenantId): array;

    /**
     * Add a branch to a hospital that is already open, and mint its first key.
     *
     * @param array{code: string, name: string, address?: string, phone?: string} $branch
     *
     * @return array{
     *     branchId: string,
     *     branchCode: string,
     *     branchName: string,
     *     syncKey: string
     * }
     *     `syncKey` is returned exactly once and is not recoverable: the row
     *     holds its SHA-256 digest.
     *
     * @throws \DomainException  a code that is not 2-8 upper-case characters, a
     *                           code already in use at this hospital, a missing
     *                           name, or a hospital with no branches yet
     * @throws \RuntimeException the hospital's database could not be opened
     */
    public function add(string $tenantId, array $branch): array;

    /**
     * Replace one branch's synchronisation key and return the new one.
     *
     * The old key stops working the moment this commits, which is the point:
     * a key that leaked is not retired by issuing a second one alongside it.
     * The branch's node is offline until somebody types the new key in, so
     * this is done when that is the lesser problem.
     *
     * The branch itself is untouched — same id, same code, same numbers. Only
     * the credential changes.
     *
     * @return array{
     *     branchId: string,
     *     branchCode: string,
     *     branchName: string,
     *     syncKey: string
     * }
     *     Shaped exactly as {@see add()}'s, so one screen shows either. As
     *     there, `syncKey` is returned once and is not recoverable.
     *
     * @throws \DomainException  no such branch at this hospital
     * @throws \RuntimeException the hospital's database could not be opened
     */
    public function reissueSyncKey(string $tenantId, string $branchId): array;
}
