<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Infrastructure\Cli;

use AlfacodeTeam\PhpIoCli\AbstractCommand;
use Plugins\HospitalPlatform\API\Contracts\HospitalOpeningContract;

/**
 * hospital:open — give a provisioned hospital its first branch and its owner.
 *
 *   hospital:open --slug=redsea --branch="Red Sea — Main" --branch-code=RS
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY THIS IS A SEPARATE STEP FROM `hospital:add`
 * ────────────────────────────────────────────────────────────────────────────
 *
 * `hospital:add` creates a database and 33 empty tables. Nothing can be done
 * with it: `POST /auth/login` needs a user, and the Hospital plugin's own
 * `createUser` needs an authenticated owner to call it. The first owner can
 * only come from outside the request cycle, which is what this is.
 *
 * It is separate because it is the step that MINTS A CREDENTIAL. Keeping it out
 * of provisioning means `hospital:add` can be run by automation — a deploy
 * script, a CI job — while the moment a password exists stays an act a person
 * performs and sees the output of.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * THE PASSWORD IS GENERATED, NOT ACCEPTED
 * ────────────────────────────────────────────────────────────────────────────
 *
 * There is no `--password`. A password on a command line is in `ps`, in the
 * shell history file, and in the CI log of whoever runs it. The generated one
 * is printed once and the account is flagged `must_change_password`, so the
 * owner replaces it on first sign-in — the Hospital plugin's AuthenticateStage
 * refuses every other route until they do.
 */
final class OpenHospitalCommand extends AbstractCommand
{
    public function __construct(
        private readonly HospitalOpeningContract $opening,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->name        = 'hospital:open';
        $this->description = 'Create a provisioned hospital\'s first branch and its owner account';

        $this->addOption('slug', '', 'The hospital, as registered by hospital:add', acceptsValue: true);
        $this->addOption('branch', '', 'Display name of the first branch', acceptsValue: true, default: '');
        $this->addOption('branch-code', '', 'Short code printed on receipts and patient numbers, e.g. RS', acceptsValue: true, default: '');
        $this->addOption('owner', '', 'Username for the owner account', acceptsValue: true, default: 'owner');
        $this->addOption('name', '', 'The owner\'s full name', acceptsValue: true, default: '');
        $this->addOption('email', '', 'The owner\'s email address', acceptsValue: true, default: '');
        $this->addOption(
            'link',
            '',
            'Mint a one-time setup link instead of a password (needs --email). '
            . 'This command does NOT send mail — it prints the link for you to pass on.',
        );
    }

    protected function handle(): int
    {
        $slug = strtolower(trim((string) $this->option('slug', '')));

        if ($slug === '') {
            $this->error('Required: --slug <hospital>');

            return self::FAILURE;
        }

        $wantsLink = (bool) $this->option('link', false);
        $email     = strtolower(trim((string) $this->option('email', '')));

        try {
            $opened = $this->opening->open(
                slug:       $slug,
                branchName: (string) $this->option('branch', ''),
                branchCode: (string) $this->option('branch-code', ''),
                owner:      [
                    'username'   => (string) $this->option('owner', 'owner'),
                    'full_name'  => (string) $this->option('name', ''),
                    'email'      => $email,
                    'credential' => $wantsLink
                        ? HospitalOpeningContract::CREDENTIAL_LINK
                        : HospitalOpeningContract::CREDENTIAL_PASSWORD,
                ],
            );
        } catch (\DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (\Throwable $e) {
            $this->error("Could not open the hospital: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->success("Hospital [{$slug}] is open.");
        $this->newLine();

        if ($opened['token'] !== null) {
            // Printed, not sent. This command has no MailPort and should not
            // grow one: a terminal is used when mail is exactly what cannot be
            // relied on, and a command that silently posted a link would give
            // no way to tell a delivered one from a lost one.
            $this->alertWarning('Shown once — only a hash of it is stored', [
                "branch     {$opened['branchName']}  ({$opened['branchCode']})",
                "username   {$opened['username']}",
                "email      " . ($opened['email'] ?? '—'),
                '',
                'Give the owner this path on their hospital\'s own hostname:',
                '',
                "  /app/set-password?token={$opened['token']}",
                '',
                "It stops working at {$opened['expiresAt']}, or as soon as it is used.",
                'Nothing has been emailed — send it yourself, or open the hospital',
                'from the platform console, which does send it.',
            ]);

            return self::SUCCESS;
        }

        $this->alertWarning('Shown once — it is stored only as a hash', [
            "branch     {$opened['branchName']}  ({$opened['branchCode']})",
            "username   {$opened['username']}",
            "password   {$opened['password']}",
            '',
            'The account must choose its own password at first sign-in; until it',
            'does, every route but the password change is refused.',
        ]);

        return self::SUCCESS;
    }
}
