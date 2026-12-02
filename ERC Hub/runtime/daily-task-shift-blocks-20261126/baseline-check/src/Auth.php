<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/AccountPresenceRepository.php';

use PDO;
use InvalidArgumentException;
use Throwable;

final class Auth
{
    private ?array $resolvedUser = null;
    private bool $userResolved = false;
    private bool $timedOut = false;
    private bool $revoked = false;
    private float $nextStreamAuthCheck = 0;

    public function __construct(
        private readonly PDO $db,
        private readonly PermissionRepository $permissions,
        private readonly int $lifetimeSeconds,
        private readonly ?AccountPresenceRepository $presence = null
    ) {
    }

    public function user(): ?array
    {
        if ($this->userResolved) {
            return $this->resolvedUser;
        }
        $this->userResolved = true;

        $userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
        $lastActivity = filter_var($_SESSION['last_activity'] ?? null, FILTER_VALIDATE_INT);
        if (!$userId) {
            // Anonymous login-page sessions still carry the CSRF token. Keeping
            // that state intact also makes concurrent favicon/tab requests safe.
            return null;
        }
        if (!$lastActivity || time() - $lastActivity >= $this->lifetimeSeconds) {
            $this->timedOut = true;
            $this->clearSession();
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            return null;
        }

        $user = $this->sessionAccount($userId);
        if (!$user || (int) $user['active'] !== 1) {
            $this->revoked = true;
            $this->logout();
            return null;
        }

        $fingerprint = PasswordCredentials::fingerprint($user);
        if (!$this->sessionCredentialsMatch($user)) {
            $this->revoked = true;
            $this->logout();
            return null;
        }
        $_SESSION['credential_fingerprint'] = $fingerprint;
        unset($user['active'], $user['password_salt'], $user['password_hash'], $user['password_iterations'], $user['password_version']);
        $user['id'] = (int) $user['id'];
        if ($user['position'] === 'Observer') {
            $observerAccess = new ObserverAccess($this->db);
            $user['observer_modules'] = $observerAccess->modulesForUser((int) $user['id']);
            $user['observer_message_actions'] = $observerAccess->messageActionsForUser((int) $user['id']);
            $user['observer_write_modules'] = $observerAccess->writeModulesForUser((int) $user['id']);
        }
        $user = array_merge($user, $this->permissions->flagsFor($user));
        $this->resolvedUser = $user;
        $this->updatePresence((int) $user['id']);
        return $this->resolvedUser;
    }

    public function recordActivity(): void
    {
        if ($this->user() !== null) {
            $_SESSION['last_activity'] = time();
        }
    }

    public function secondsUntilTimeout(): int
    {
        $lastActivity = (int) ($_SESSION['last_activity'] ?? 0);
        return $lastActivity > 0
            ? max(0, $this->lifetimeSeconds - (time() - $lastActivity))
            : 0;
    }

    public function idleTimeoutSeconds(): int
    {
        return $this->lifetimeSeconds;
    }

    public function timedOut(): bool
    {
        return $this->timedOut;
    }

    public function revoked(): bool
    {
        return $this->revoked;
    }

    /** Also usable after session_write_close(): never reopens or rewrites the session. */
    public function sessionIsCurrent(): bool
    {
        $userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$userId || $userId < 1) return false;
        $account = $this->sessionAccount($userId);
        return $account !== null && (int) $account['active'] === 1 && $this->sessionCredentialsMatch($account);
    }

    /** Stop existing live connections promptly when an account's sessions are revoked. */
    public function keepStreamAuthenticated(): bool
    {
        $now = microtime(true);
        if ($now < $this->nextStreamAuthCheck) return true;
        if ($this->sessionIsCurrent()) {
            $this->nextStreamAuthCheck = $now + 3;
            return true;
        }
        echo "event: session\ndata: {\"reason\":\"session_revoked\"}\n\n";
        flush();
        return false;
    }

    public function attempt(string $username, string $password, string $ipAddress): array
    {
        $username = trim($username);
        $normalised = mb_strtolower($username);
        if ($username === '' || $password === '') {
            return ['ok' => false, 'message' => 'Enter your username and password.'];
        }

        if ($this->rateLimited($normalised, $ipAddress)) {
            return ['ok' => false, 'message' => 'Too many sign-in attempts. Please wait 15 minutes and try again.'];
        }

        $statement = $this->db->prepare(
            'SELECT id, username, display_name, position, password_salt, password_hash, password_iterations, active, ' . PasswordCredentials::VERSION_SQL . ' AS password_version
             FROM users WHERE LOWER(username) = ? LIMIT 1'
        );
        $statement->execute([$normalised]);
        $user = $statement->fetch();

        $valid = $user && (int) $user['active'] === 1 && PasswordCredentials::verify($password, $user);
        $this->logVerification($normalised, $ipAddress, (bool) $valid);

        if (!$valid) {
            return ['ok' => false, 'message' => 'The username or password is not recognised.'];
        }

        $this->clearSession();
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['auth_password_version'] = (string) $user['password_version'];
        $_SESSION['credential_fingerprint'] = PasswordCredentials::fingerprint($user);
        $_SESSION['last_activity'] = time();
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $this->db->prepare('UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = ?')->execute([(int) $user['id']]);
        $this->db->exec("DELETE FROM hub_login_attempts WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY)");
        $this->userResolved = false;
        $this->resolvedUser = null;
        $this->timedOut = false;
        $this->revoked = false;

        return ['ok' => true, 'user' => $this->user()];
    }

    public function changePassword(array $input, string $ipAddress): void
    {
        $actor = $this->user();
        if (!$actor) throw new InvalidArgumentException('Sign in again before changing your password.');
        foreach (['current_password', 'new_password', 'password_confirmation'] as $field) {
            if (!is_string($input[$field] ?? null)) throw new InvalidArgumentException('Complete all three password fields.');
        }
        $current = $input['current_password'];
        $password = $input['new_password'];
        if ($current === '' || mb_strlen($current) > PasswordCredentials::MAX_LENGTH) throw new InvalidArgumentException('Enter your current password.');
        PasswordCredentials::validate($password);
        if (!hash_equals($password, $input['password_confirmation'])) throw new InvalidArgumentException('The new passwords do not match.');
        $username = mb_strtolower((string) $actor['username']);
        if ($this->rateLimited($username, $ipAddress)) throw new InvalidArgumentException('Too many password attempts. Please wait 15 minutes and try again.');

        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare('SELECT id, username, display_name, position, active, password_salt, password_hash, password_iterations FROM users WHERE id = ? FOR UPDATE');
            $statement->execute([(int) $actor['id']]);
            $record = $statement->fetch();
            if (!$record || (int) $record['active'] !== 1) throw new InvalidArgumentException('Your account is no longer active. Sign in again.');
            if (!PasswordCredentials::verify($current, $record)) {
                $this->db->rollBack();
                $this->logVerification($username, $ipAddress, false);
                throw new InvalidArgumentException('Your current password is incorrect.');
            }
            if (hash_equals($current, $password)) throw new InvalidArgumentException('Choose a new password that is different from your current password.');
            [$salt, $hash] = PasswordCredentials::create($password);
            $this->db->prepare('UPDATE users SET password_salt = ?, password_hash = ?, password_iterations = ? WHERE id = ?')
                ->execute([$salt, $hash, PasswordCredentials::ITERATIONS, (int) $actor['id']]);
            $version = PasswordCredentials::invalidateSessions($this->db, (int) $actor['id']);
            $this->db->prepare('INSERT INTO hub_account_audit (action, target_user_id, target_username, display_name, position, active, password_changed, observer_modules, actor_user_id, actor_username)
                VALUES (?, ?, ?, ?, ?, 1, 1, ?, ?, ?)')->execute(['password_changed', (int) $actor['id'], $record['username'], $record['display_name'], $record['position'],
                    implode(',', $actor['observer_modules'] ?? []), (int) $actor['id'], $record['username']]);
            $this->logVerification($username, $ipAddress, true);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
        $_SESSION['auth_password_version'] = $version;
        $_SESSION['credential_fingerprint'] = PasswordCredentials::fingerprint(['password_salt' => $salt, 'password_hash' => $hash, 'password_iterations' => PasswordCredentials::ITERATIONS]);
        $_SESSION['last_activity'] = time();
        $this->updatePresence((int) $actor['id'], true);
    }

    private function updatePresence(int $userId, bool $force = false): void
    {
        if (!$this->presence || session_status() !== PHP_SESSION_ACTIVE) return;
        $now = time();
        if (!$force && $now - (int) ($_SESSION['presence_updated_at'] ?? 0) < AccountPresenceRepository::HEARTBEAT_SECONDS) return;
        try {
            $key = $_SESSION['presence_key'] ?? '';
            if (!is_string($key) || !preg_match('/^[0-9a-f]{32}$/D', $key)) $key = bin2hex(random_bytes(16));
            $this->presence->heartbeat($userId, $key, (string) ($_SESSION['auth_password_version'] ?? ''), (string) $_SESSION['credential_fingerprint']);
            $_SESSION['presence_key'] = $key;
            $_SESSION['presence_updated_at'] = $now;
            if ($now - (int) ($_SESSION['presence_cleaned_at'] ?? 0) >= 3600) {
                $this->presence->purgeExpired();
                $_SESSION['presence_cleaned_at'] = $now;
            }
        } catch (Throwable $error) {
            // Connectivity is supplementary; a presence outage must not stop sign-in.
            error_log('Hub account presence could not update: ' . $error->getMessage());
        }
    }

    private function sessionAccount(int $userId): ?array
    {
        $statement = $this->db->prepare(
            "SELECT id, username, display_name, COALESCE(initials, '') AS initials,
                    COALESCE(avatar_colour, '') AS avatar_colour, position, active,
                    password_salt, password_hash, password_iterations, " . PasswordCredentials::VERSION_SQL . " AS password_version
             FROM users WHERE id = ? LIMIT 1"
        );
        $statement->execute([$userId]);
        $record = $statement->fetch();
        return is_array($record) ? $record : null;
    }

    private function sessionCredentialsMatch(array $account): bool
    {
        $version = $_SESSION['auth_password_version'] ?? '';
        $fingerprint = $_SESSION['credential_fingerprint'] ?? null;
        return is_string($version) && hash_equals((string) $account['password_version'], $version)
            && ($fingerprint === null || is_string($fingerprint) && hash_equals($fingerprint, PasswordCredentials::fingerprint($account)));
    }

    private function rateLimited(string $username, string $ipAddress): bool
    {
        $statement = $this->db->prepare("SELECT SUM(CASE WHEN username = ? THEN 1 ELSE 0 END) AS username_failures,
            SUM(CASE WHEN ip_address = ? THEN 1 ELSE 0 END) AS ip_failures FROM hub_login_attempts
            WHERE succeeded = 0 AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE)");
        $statement->execute([$username, $ipAddress]);
        $rates = $statement->fetch() ?: [];
        return (int) ($rates['username_failures'] ?? 0) >= 5 || (int) ($rates['ip_failures'] ?? 0) >= 20;
    }

    private function logVerification(string $username, string $ipAddress, bool $valid): void
    {
        $this->db->prepare('INSERT INTO hub_login_attempts (username, ip_address, succeeded) VALUES (?, ?, ?)')->execute([$username, $ipAddress, $valid ? 1 : 0]);
    }

    public function logout(): void
    {
        $this->clearSession();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public function logoutEverywhere(): void
    {
        $actor = $this->user();
        // A stale session must never invalidate a later, fresh sign-in.
        if ($actor !== null && $this->sessionIsCurrent()) {
            PasswordCredentials::invalidateSessions($this->db, (int) $actor['id']);
        }
        $this->logout();
    }

    public function csrfToken(): string
    {
        if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    public function validCsrf(?string $token): bool
    {
        return is_string($token)
            && isset($_SESSION['csrf_token'])
            && is_string($_SESSION['csrf_token'])
            && hash_equals($_SESSION['csrf_token'], $token);
    }

    private function clearSession(): void
    {
        if ($this->presence && is_string($_SESSION['presence_key'] ?? null)) {
            try { $this->presence->leave($_SESSION['presence_key']); }
            catch (Throwable $error) { error_log('Hub account presence could not clear: ' . $error->getMessage()); }
        }
        $_SESSION = [];
        $this->resolvedUser = null;
        $this->userResolved = true;
    }
}
