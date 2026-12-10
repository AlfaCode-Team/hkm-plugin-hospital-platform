<?php

declare(strict_types=1);

namespace Plugins\HospitalPlatform\Infrastructure\Cli;

use AlfacodeTeam\PhpIoCli\AbstractCommand;
use AlfacodeTeam\PhpIoCli\Components\Password;
use AlfacodeTeam\PhpIoCli\Components\TextInput;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HashingPort;

/**
 * platform:admin:add — create an operator for the control plane.
 *
 *   hkm cli platform:admin:add --email=ops@example.com
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY THIS IS A COMMAND AND NOT A PAGE
 * ────────────────────────────────────────────────────────────────────────────
 *
 * The control-plane console can create hospitals, which means creating
 * databases. A page that could create the account which can do that would make
 * the login decorative — the first request to reach the host would simply
 * enrol itself. So the first operator is minted here, by somebody with shell
 * access, and every later one by an operator already signed in.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY IT WRITES `users` DIRECTLY INSTEAD OF CALLING UserServiceContract
 * ────────────────────────────────────────────────────────────────────────────
 *
 * `UserServiceContract::register()` is the better path for an ordinary user and
 * the wrong one here: it would make the control plane depend on
 * `user.management` — pulling that whole module, and the scoped container to
 * build it, into a command that runs once per deployment to write a single row.
 * The cost of the shortcut is this file owning the ULID shape and the password
 * floor, which is why both are spelled out below rather than assumed.
 */
final class AddPlatformAdminCommand extends AbstractCommand
{
    /** Crockford base32, as the User plugin's Ulid value object spells it. */
    private const string ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /** Short enough to be typed, long enough that bcrypt cost 12 is the slow part. */
    private const int MIN_PASSWORD = 12;

    public function __construct(
        private readonly DatabasePort $central,
        private readonly HashingPort $hasher,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->name        = 'platform:admin:add';
        $this->description = 'Create an operator who can sign in to the control plane and add hospitals';

        $this->addOption('email', '', 'Sign-in email', acceptsValue: true);
        $this->addOption('username', '', 'Display name (defaults to the email local part)', acceptsValue: true);
        $this->addOption('password', '', 'Password — omit to be prompted without echo', acceptsValue: true);
        $this->addOption('promote', '', 'Grant platform-admin to an EXISTING user instead of creating one');
    }

    protected function handle(): int
    {
        $email = strtolower(trim((string) $this->option('email', '')));

        if ($email === '' && $this->isInteractive()) {
            $email = strtolower((string) (new TextInput('Sign-in email'))
                ->validate(static fn (string $v): ?string =>
                    filter_var(trim($v), \FILTER_VALIDATE_EMAIL) !== false ? null : 'Enter a valid email address.')
                ->run());
        }

        if (filter_var($email, \FILTER_VALIDATE_EMAIL) === false) {
            $this->error('Required: --email <a valid address>');

            return self::FAILURE;
        }

        $existing = $this->central->queryOne(
            'SELECT user_id, is_platform_admin FROM users WHERE email = :e AND deleted_at IS NULL',
            ['e' => $email],
        );

        if ($existing !== null) {
            return $this->promote($email, $existing);
        }

        if ($this->hasOption('promote')) {
            $this->error("No user with the email [{$email}] — drop --promote to create one.");

            return self::FAILURE;
        }

        $username = trim((string) $this->option('username', ''));
        if ($username === '') {
            $username = substr($email, 0, (int) strpos($email, '@'));
        }

        $password = (string) $this->option('password', '');

        if ($password === '') {
            if (!$this->isInteractive()) {
                $this->error('Required: --password (or run in a terminal to be prompted without echo).');

                return self::FAILURE;
            }

            $prompted = $this->promptPassword();

            if ($prompted === null) {
                return self::FAILURE;
            }

            $password = $prompted;
        }

        if (\strlen($password) < self::MIN_PASSWORD) {
            $this->error('The password must be at least ' . self::MIN_PASSWORD . ' characters.');

            return self::FAILURE;
        }

        // username is UNIQUE, so a second admin whose email shares a local part
        // ("ops@a.test" then "ops@b.test") would collide on the index rather
        // than on anything the operator typed. Suffix instead of failing.
        $username = $this->freeUsername($username);

        $this->central->execute(
            'INSERT INTO users (user_id, username, email, password_hash, is_platform_admin, email_verified_at)'
            . ' VALUES (:id, :u, :e, :p, 1, :now)',
            [
                'id'  => $this->ulid(),
                'u'   => $username,
                'e'   => $email,
                'p'   => $this->hasher->make($password),
                // Verified on creation: there is no mail path on the control
                // plane, and an operator who cannot sign in because no address
                // confirmed itself is a deployment that cannot be administered.
                'now' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ],
        );

        $this->success("Platform administrator [{$email}] created.");
        $this->muted('  Sign in at the control-plane host, e.g. http://admin.hms.local/auth/login');

        return self::SUCCESS;
    }

    /**
     * Ask for a password without echo, enforcing the length floor by RE-ASKING.
     *
     * `TextInput` has a `validate()` that refuses to submit until a validator
     * returns null; `Password` does NOT — it has only `showStrength()`, and its
     * ENTER binding stops unconditionally. Chaining `validate()` onto it looks
     * symmetrical and is a fatal `Call to undefined method`, which is how this
     * command shipped broken: nothing static catches it, because the call is
     * only reached when a terminal prompts.
     *
     * Three attempts, then the command fails. An unbounded loop asking for a
     * secret has no visible way out — the value is masked, so a stray keystroke
     * looks identical to a short password — and a prompt a deployment cannot
     * escape is worse than one that gives up and tells you the flag to use.
     *
     * @return string|null null when the floor was never met
     */
    private function promptPassword(): ?string
    {
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $value = (string) (new Password('Password'))->showStrength()->run();

            if (\strlen($value) >= self::MIN_PASSWORD) {
                return $value;
            }

            $this->error(
                'At least ' . self::MIN_PASSWORD . ' characters — that one was ' . \strlen($value) . '.',
            );
        }

        $this->error('No password accepted after 3 attempts. Re-run with --password to pass one directly.');

        return null;
    }

    /** @param array{user_id: string, is_platform_admin: mixed} $existing */
    private function promote(string $email, array $existing): int
    {
        if ((int) $existing['is_platform_admin'] === 1) {
            $this->info("[{$email}] is already a platform administrator — nothing to do.");

            return self::SUCCESS;
        }

        if (!$this->hasOption('promote')) {
            $this->error(
                "A user with the email [{$email}] already exists. Re-run with --promote to grant it "
                . 'platform-admin, which lets it create hospitals across the whole fleet.',
            );

            return self::FAILURE;
        }

        $this->central->execute(
            'UPDATE users SET is_platform_admin = 1 WHERE user_id = :id',
            ['id' => $existing['user_id']],
        );

        $this->success("[{$email}] is now a platform administrator.");

        return self::SUCCESS;
    }

    private function freeUsername(string $wanted): string
    {
        $candidate = $wanted;

        for ($i = 2; $i < 100; $i++) {
            $taken = $this->central->queryOne(
                'SELECT user_id FROM users WHERE username = :u',
                ['u' => $candidate],
            );

            if ($taken === null) {
                return $candidate;
            }

            $candidate = $wanted . $i;
        }

        return $wanted . '-' . bin2hex(random_bytes(3));
    }

    /**
     * A 26-character Crockford ULID: 48-bit millisecond time, then 80 random bits.
     *
     * The random tail is drawn as 16 independent 5-bit values rather than
     * sliced out of 10 bytes. Slicing is the obvious way and it is wrong: at 5
     * usable bits per byte it has to reuse bytes to reach 16 characters, which
     * silently spends about half the entropy the length advertises.
     */
    private function ulid(): string
    {
        $time = (int) (microtime(true) * 1000);
        $out  = '';

        // Most significant character first.
        for ($i = 9; $i >= 0; $i--) {
            $out .= self::ALPHABET[($time >> (5 * $i)) & 31];
        }

        for ($i = 0; $i < 16; $i++) {
            $out .= self::ALPHABET[random_int(0, 31)];
        }

        return $out;
    }

    private function isInteractive(): bool
    {
        return \function_exists('stream_isatty') && @stream_isatty(\STDIN);
    }
}
