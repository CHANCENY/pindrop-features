<?php

declare(strict_types=1);

namespace Simp\Pindrop\Modules\xvideos\src\Service;

use DateInterval;
use DateTime;
use RuntimeException;
use Simp\Pindrop\Database\DatabaseService;
use Simp\Pindrop\Entity\User\CurrentUser;
use Simp\Pindrop\Entity\User\User;
use Simp\Pindrop\Entity\User\UserVerification;
use Simp\Pindrop\FactorAuthentication\TwoFactorManager;
use Simp\Pindrop\Logger\LoggerInterface;
use Simp\Pindrop\Modules\admin\src\Plugin\TwoFactorSettings;
use Simp\Pindrop\Session\SessionStorage;
use Simp\Pindrop\Settings\Settings;

/**
 * Account rules for the client portal: registration, email verification, sign-in.
 *
 * This reuses the framework's User, UserVerification and CurrentUser classes (the same storage the
 * admin login uses), so a client can also sign in through /user/login. Deliberate differences
 * from the admin login:
 *  - the session id is regenerated at sign-in (prevents session fixation)
 *  - 2FA fails CLOSED: if it is enabled but its provider cannot be found, sign-in is refused
 *  - unverified (pending) accounts cannot sign in
 *  - nothing a visitor submits (passwords especially) is ever written to a log
 */
final class ClientAccountService
{
    /** Role given to self-registered clients. It is the only role the Xvideos API accepts. */
    public const string CLIENT_ROLE = 'developer';

    public const int MIN_PASSWORD_LENGTH = 10;
    /** bcrypt ignores everything after 72 bytes, so longer passwords would be silently truncated. */
    public const int MAX_PASSWORD_BYTES = 72;

    public const string USERNAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{2,31}$/D';

    public const string SIGN_IN_OK = 'ok';
    public const string SIGN_IN_INVALID = 'invalid';
    public const string SIGN_IN_PENDING = 'pending';
    public const string SIGN_IN_BLOCKED = 'blocked';
    public const string SIGN_IN_STAFF = 'staff';

    public const string REGISTERED = 'created';
    public const string REGISTERED_RESEND = 'resend';
    public const string REGISTERED_IGNORED = 'ignored';

    private const array COMMON_PASSWORDS = [
        'password', 'password1', 'password12', 'password123', 'passw0rd123', '1234567890', '12345678910',
        'qwertyuiop', 'qwerty12345', 'iloveyou123', 'letmein1234', 'welcome1234', 'administrator',
        'abcdefghij', 'abcd123456', '0123456789',
    ];

    private static ?string $dummyHash = null;

    public function __construct(
        private readonly DatabaseService $db,
        private readonly LoggerInterface $logger
    ) {
    }

    // ── Registration ─────────────────────────────────────────────────────────

    /**
     * Create a pending client account, or quietly handle an address that is already registered.
     *
     * The caller must show the same message for every non-exception result so that this form
     * cannot be used to find out which email addresses have accounts.
     *
     * @param array<string,mixed> $input
     * @return array{status:string, user:?User, token:?string}
     * @throws ValidationException with per-field messages that are safe to display
     */
    public function register(array $input, ?string $ip = null, ?string $userAgent = null): array
    {
        $username = trim((string) ($input['username'] ?? ''));
        $email = mb_strtolower(trim((string) ($input['email'] ?? '')));
        $password = (string) ($input['password'] ?? '');
        $confirm = (string) ($input['password_confirm'] ?? '');

        $errors = [];

        if (preg_match(self::USERNAME_PATTERN, $username) !== 1) {
            $errors['username'] = 'Use 3 to 32 letters, numbers, dots, dashes or underscores, starting with a letter or number.';
        }

        if ($email === '' || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Enter a valid email address.';
        }

        if ($passwordError = $this->passwordProblem($password, $username, $email)) {
            $errors['password'] = $passwordError;
        } elseif (!hash_equals($password, $confirm)) {
            $errors['password_confirm'] = 'The two passwords do not match.';
        }

        if (empty($input['confirm_age'])) {
            $errors['confirm_age'] = 'You must confirm that you are 18 or older.';
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $existing = User::loadByEmail($email, $this->db);
        if ($existing !== null) {
            return $this->handleExistingEmail($existing, $ip, $userAgent);
        }

        if (User::loadByUsername($username, $this->db) !== null) {
            throw new ValidationException(['username' => 'That username is already taken.']);
        }

        $user = new User([], $this->db);
        $user->setUsername($username);
        $user->setEmail($email);
        $user->setPassword($password);
        $user->setRole(self::CLIENT_ROLE);
        $user->setStatus(User::STATUS_PENDING);

        try {
            $saved = $user->save();
        } catch (\Throwable $e) {
            $saved = false;
            $this->logger->error('Client registration save failed', ['error' => $e->getMessage()]);
        }

        if (!$saved) {
            // A concurrent request may have just registered the same address.
            $raced = User::loadByEmail($email, $this->db);
            if ($raced !== null) {
                return ['status' => self::REGISTERED_IGNORED, 'user' => null, 'token' => null];
            }
            throw new RuntimeException('The account could not be created.');
        }

        $token = $this->issueVerificationToken($user, $ip, $userAgent);
        $this->logger->info('Client registered', ['user_id' => $user->getId()]);

        return ['status' => self::REGISTERED, 'user' => $user, 'token' => $token];
    }

    /** @return array{status:string, user:?User, token:?string} */
    private function handleExistingEmail(User $existing, ?string $ip, ?string $userAgent): array
    {
        // A pending account just needs a fresh link, which also covers "I never got the email".
        if ($existing->getStatus() === User::STATUS_PENDING) {
            return [
                'status' => self::REGISTERED_RESEND,
                'user' => $existing,
                'token' => $this->issueVerificationToken($existing, $ip, $userAgent),
            ];
        }

        $this->logger->info('Registration attempted for an existing account', ['user_id' => $existing->getId()]);

        return ['status' => self::REGISTERED_IGNORED, 'user' => null, 'token' => null];
    }

    private function issueVerificationToken(User $user, ?string $ip, ?string $userAgent): ?string
    {
        $verification = UserVerification::createEmailVerificationToken(
            $this->db,
            $this->logger,
            (int) $user->getId(),
            $user->getEmail(),
            $ip,
            $userAgent
        );

        return $verification?->getToken();
    }

    private function passwordProblem(string $password, string $username, string $email): ?string
    {
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            return 'Use at least ' . self::MIN_PASSWORD_LENGTH . ' characters.';
        }
        if (strlen($password) > self::MAX_PASSWORD_BYTES) {
            return 'Use at most ' . self::MAX_PASSWORD_BYTES . ' bytes (about 72 characters).';
        }
        if (str_contains($password, "\0")) {
            return 'That password contains an unsupported character.';
        }

        $lower = mb_strtolower($password);
        $local = strstr($email, '@', true) ?: $email;
        if (
            in_array($lower, self::COMMON_PASSWORDS, true)
            || $lower === mb_strtolower($username)
            || $lower === $email
            || $lower === $local
            || preg_match('/^(.)\1+$/u', $password) === 1
        ) {
            return 'That password is too easy to guess. Choose something less common.';
        }

        return null;
    }

    // ── Email verification ───────────────────────────────────────────────────

    public function verifyEmail(string $token): bool
    {
        if ($token === '' || strlen($token) > 255) {
            return false;
        }

        $verification = UserVerification::findByToken($this->db, $this->logger, $token);
        if (
            $verification === null
            || !$verification->isValid()
            || $verification->getTokenType() !== UserVerification::TOKEN_TYPE_EMAIL_VERIFICATION
        ) {
            return false;
        }

        $user = $verification->getUser();
        if ($user === null) {
            return false;
        }

        $user->setEmailVerifiedAt(new DateTime());
        // Only a pending account is activated. A banned or suspended one stays that way.
        if ($user->getStatus() === User::STATUS_PENDING) {
            $user->setStatus(User::STATUS_ACTIVE);
        }

        if (!$user->save()) {
            return false;
        }

        $verification->markAsUsed();
        $this->logger->info('Client email verified', ['user_id' => $user->getId()]);

        return true;
    }

    // ── Sign-in ──────────────────────────────────────────────────────────────

    /**
     * Check credentials. Unknown email, wrong password and a locked account all return the same
     * SIGN_IN_INVALID, and all burn comparable time, so the form does not reveal which accounts exist.
     *
     * @return array{status:string, user:?User}
     */
    public function attempt(string $email, string $password, ?string $ip, ?string $userAgent): array
    {
        $email = mb_strtolower(trim($email));
        $user = ($email !== '' && strlen($email) <= 254) ? User::loadByEmail($email, $this->db) : null;

        if ($user === null || $user->isLocked()) {
            $this->burnTime($password);
            return ['status' => self::SIGN_IN_INVALID, 'user' => null];
        }

        if (!$user->verifyPassword($password)) {
            $user->recordFailedLogin();
            $user->save();
            $this->logger->warning('Client sign-in failed', ['user_id' => $user->getId(), 'ip' => $ip]);
            return ['status' => self::SIGN_IN_INVALID, 'user' => null];
        }

        // From here the password was correct, so it is safe to say more about the account.
        $status = $user->getStatus();
        if ($status === User::STATUS_PENDING) {
            return ['status' => self::SIGN_IN_PENDING, 'user' => null];
        }
        if ($status !== User::STATUS_ACTIVE) {
            return ['status' => self::SIGN_IN_BLOCKED, 'user' => null];
        }
        if ($user->getRole() !== self::CLIENT_ROLE) {
            return ['status' => self::SIGN_IN_STAFF, 'user' => null];
        }

        $user->recordLogin((string) $ip, (string) $userAgent);
        $user->save();

        return ['status' => self::SIGN_IN_OK, 'user' => $user];
    }

    /**
     * Site-wide two-factor gate, matching the admin login but failing closed.
     *
     * @return string|null URL of the provider's challenge page, or null when 2FA is not enabled
     * @throws RuntimeException when 2FA is enabled but cannot be completed, so sign-in must stop
     */
    public function twoFactorChallengeUrl(User $user): ?string
    {
        $setting = (new Settings($this->db))->getSetting((new TwoFactorSettings())->settingKey());
        if ($setting === null || (int) $setting->get('is_enabled') !== 1) {
            return null;
        }

        $key = $setting->get('two_factor_key');
        $provider = (is_string($key) && $key !== '')
            ? (new TwoFactorManager(\getAppContainer()->get('plugin.manager')))->getTwofactorAuthenticationProvider($key)
            : null;

        if ($provider === null) {
            $this->logger->error('Two-factor is enabled but its provider is unavailable; sign-in refused');
            throw new RuntimeException('Two-factor authentication is unavailable.');
        }

        SessionStorage::add('two_factor_session', [
            'provider' => $provider->key(),
            'user' => $user->getId(),
        ]);

        return $provider->redirectLink();
    }

    /**
     * Start a logged-in session for a user whose credentials (and 2FA) are already checked.
     *
     * @return string|null the new session id, null when the session row could not be stored
     */
    public function openSession(User $user, ?string $ip, ?string $userAgent): ?string
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        $sessionId = session_id();
        if ($sessionId === '' || $sessionId === false) {
            return null;
        }

        $session = new CurrentUser($this->db, $this->logger);
        $session->setUserId((int) $user->getId());
        $session->setSessionId($sessionId);
        $session->setIpAddress($ip);
        $session->setUserAgent($userAgent);
        $session->setExpiresAt((new DateTime())->add(new DateInterval('PT24H')));
        $session->setUser($user);
        $session->setUserData($user->toArray());

        return $session->create() ? $sessionId : null;
    }

    /** End the current session: delete its row, empty it, and issue a fresh anonymous id. */
    public function closeSession(): void
    {
        $sessionId = session_id();
        if ($sessionId !== '' && $sessionId !== false) {
            CurrentUser::findBySessionId($this->db, $this->logger, $sessionId)?->delete();
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
    }

    private function burnTime(string $password): void
    {
        self::$dummyHash ??= password_hash('not-a-real-password', PASSWORD_DEFAULT);
        password_verify($password . 'x', self::$dummyHash);
    }
}
