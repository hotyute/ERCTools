<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class AccountCreatorRepository
{
    private const PASSWORD_ITERATIONS = PasswordCredentials::ITERATIONS;
    private const POSITIONS = ['Administrator', 'Supervisor', 'Manager', 'ERC', 'Observer'];

    public function __construct(private readonly PDO $db)
    {
    }

    public function overview(array $actor): array
    {
        $this->assertAdministrator($actor);

        $accounts = $this->db->query(
            "SELECT id, username, display_name, COALESCE(initials, '') AS initials,
                    COALESCE(avatar_colour, '') AS avatar_colour, position, active,
                    DATE_FORMAT(created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(last_login_at, '%Y-%m-%dT%H:%i:%sZ') AS last_login_at
             FROM users
             ORDER BY active DESC,
                      FIELD(position, 'Administrator', 'Supervisor', 'Manager', 'ERC', 'Observer'),
                      display_name, username"
        )->fetchAll();

        $accessByUser = [];
        foreach ($this->db->query('SELECT user_id, module_key FROM hub_observer_module_access')->fetchAll() as $access) {
            $accessByUser[(int) $access['user_id']][] = (string) $access['module_key'];
        }

        foreach ($accounts as &$account) {
            $account['id'] = (int) $account['id'];
            $account['active'] = (bool) $account['active'];
            $knownAccess = array_values(array_filter(
                $accessByUser[$account['id']] ?? [],
                static fn (string $key): bool => isset(ObserverAccess::MODULES[$key])
            ));
            $account['observer_modules'] = $account['position'] === 'Observer'
                ? ObserverAccess::normaliseModules($knownAccess) : [];
            $account['observer_write_modules'] = $account['position'] === 'Observer'
                ? ObserverAccess::writeModulesFromKeys($accessByUser[$account['id']] ?? []) : [];
            $knownMessageActions = array_map(
                static fn (string $key): string => substr($key, strlen('messages:')),
                array_values(array_filter(
                    $accessByUser[$account['id']] ?? [],
                    static fn (string $key): bool => str_starts_with($key, 'messages:')
                ))
            );
            $account['observer_message_actions'] = $account['position'] === 'Observer'
                && in_array('messages', $account['observer_modules'], true)
                ? array_values(array_filter(
                    array_keys(ObserverAccess::MESSAGE_ACTIONS),
                    static fn (string $action): bool => in_array($action, $knownMessageActions, true)
                )) : [];
        }
        unset($account);

        $history = $this->db->query(
            "SELECT id, action, target_user_id, target_username, display_name, position, active,
                    password_changed, observer_modules, actor_user_id, actor_username,
                    DATE_FORMAT(created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at
             FROM hub_account_audit
             ORDER BY created_at DESC, id DESC
             LIMIT 30"
        )->fetchAll();

        foreach ($history as &$entry) {
            $entry['id'] = (int) $entry['id'];
            $entry['target_user_id'] = $entry['target_user_id'] === null ? null : (int) $entry['target_user_id'];
            $entry['actor_user_id'] = $entry['actor_user_id'] === null ? null : (int) $entry['actor_user_id'];
            $entry['active'] = (bool) $entry['active'];
            $entry['password_changed'] = (bool) $entry['password_changed'];
            $grantKeys = $entry['observer_modules'] === null || $entry['observer_modules'] === ''
                ? [] : explode(',', (string) $entry['observer_modules']);
            $entry['observer_modules'] = array_values(array_filter(
                $grantKeys,
                static fn (string $key): bool => isset(ObserverAccess::MODULES[$key])
            ));
            $entry['observer_message_actions'] = array_values(array_filter(
                array_keys(ObserverAccess::MESSAGE_ACTIONS),
                static fn (string $action): bool => in_array('messages:' . $action, $grantKeys, true)
            ));
            $entry['observer_write_modules'] = ObserverAccess::writeModulesFromKeys($grantKeys);
        }
        unset($entry);

        $stats = [
            'total' => count($accounts),
            'active' => 0,
            'inactive' => 0,
            'administrators' => 0,
        ];
        foreach ($accounts as $account) {
            $account['active'] ? $stats['active']++ : $stats['inactive']++;
            if ($account['position'] === 'Administrator' && $account['active']) {
                $stats['administrators']++;
            }
        }

        return [
            'accounts' => $accounts,
            'history' => $history,
            'stats' => $stats,
            'positions' => self::POSITIONS,
            'observer_modules' => ObserverAccess::MODULES,
            'observer_write_scopes' => ObserverAccess::WRITE_SCOPES,
            'observer_message_actions' => ObserverAccess::MESSAGE_ACTIONS,
            'password_iterations' => self::PASSWORD_ITERATIONS,
            'current_user_id' => (int) ($actor['id'] ?? 0),
        ];
    }

    public function create(array $payload, array $actor): array
    {
        $this->assertAdministrator($actor);
        $input = $this->normalise($payload, true);
        [$salt, $hash] = $this->passwordRecord($input['password']);

        $this->db->beginTransaction();
        try {
            $existing = $this->db->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1 FOR UPDATE');
            $existing->execute([$input['username']]);
            if ($existing->fetchColumn() !== false) {
                throw new InvalidArgumentException('That username already belongs to an ERC Tools account. Select it below if you need to update it.');
            }

            $statement = $this->db->prepare(
                'INSERT INTO users
                    (username, display_name, position, pod, password_salt, password_hash, password_iterations, active)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $statement->execute([
                $input['username'],
                $input['display_name'],
                $input['position'],
                'Pod 1',
                $salt,
                $hash,
                self::PASSWORD_ITERATIONS,
                $input['active'] ? 1 : 0,
            ]);
            $userId = (int) $this->db->lastInsertId();

            if ($input['position'] !== 'Observer') {
                $this->db->prepare(
                    'INSERT IGNORE INTO hub_leave_entitlements
                        (user_id, leave_year, allowance_days, updated_by_user_id)
                     VALUES (?, ?, 28.00, ?)'
                )->execute([$userId, (int) date('Y'), (int) $actor['id']]);
            }

            (new ObserverAccess($this->db))->replaceForUser($userId, $input['observer_modules'], (int) $actor['id'], $input['observer_message_actions'], $input['observer_write_modules']);

            $this->audit('created', $userId, $input, true, $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($throwable instanceof PDOException && (string) $throwable->getCode() === '23000') {
                throw new InvalidArgumentException('That username already belongs to an ERC Tools account.');
            }
            throw $throwable;
        }

        return $this->overview($actor);
    }

    public function update(int $userId, array $payload, array $actor): array
    {
        $this->assertAdministrator($actor);
        if ($userId <= 0) {
            throw new InvalidArgumentException('Choose an account to update.');
        }
        if ($userId === (int) ($actor['id'] ?? 0)) {
            throw new InvalidArgumentException('Your signed-in account is protected here. Use a separate password-change flow for your own account.');
        }

        $input = $this->normalise($payload, false);
        $passwordChanged = $input['password'] !== '';
        $passwordRecord = $passwordChanged ? $this->passwordRecord($input['password']) : null;

        $this->db->beginTransaction();
        try {
            $targetStatement = $this->db->prepare('SELECT id, username FROM users WHERE id = ? LIMIT 1 FOR UPDATE');
            $targetStatement->execute([$userId]);
            $target = $targetStatement->fetch();
            if (!$target) {
                throw new InvalidArgumentException('That ERC Tools account no longer exists.');
            }

            if ($passwordRecord !== null) {
                $statement = $this->db->prepare(
                    'UPDATE users
                     SET display_name = ?, position = ?, active = ?, password_salt = ?, password_hash = ?, password_iterations = ?
                     WHERE id = ?'
                );
                $statement->execute([
                    $input['display_name'],
                    $input['position'],
                    $input['active'] ? 1 : 0,
                    $passwordRecord[0],
                    $passwordRecord[1],
                    self::PASSWORD_ITERATIONS,
                    $userId,
                ]);
                PasswordCredentials::invalidateSessions($this->db, $userId);
            } else {
                $this->db->prepare(
                    'UPDATE users SET display_name = ?, position = ?, active = ? WHERE id = ?'
                )->execute([
                    $input['display_name'],
                    $input['position'],
                    $input['active'] ? 1 : 0,
                    $userId,
                ]);
            }

            (new ObserverAccess($this->db))->replaceForUser($userId, $input['observer_modules'], (int) $actor['id'], $input['observer_message_actions'], $input['observer_write_modules']);
            $input['username'] = (string) $target['username'];
            $this->audit('updated', $userId, $input, $passwordChanged, $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return $this->overview($actor);
    }

    private function normalise(array $payload, bool $creating): array
    {
        $username = trim((string) ($payload['username'] ?? ''));
        if ($creating && (
            mb_strlen($username) < 2
            || mb_strlen($username) > 128
            || !preg_match('/^[\p{L}\p{N}][\p{L}\p{N}._@-]{1,127}$/u', $username)
        )) {
            throw new InvalidArgumentException('Use a 2–128 character username made from letters, numbers, dots, underscores, hyphens or @.');
        }

        $displayName = trim((string) ($payload['display_name'] ?? ''));
        if ($displayName === '') {
            $displayName = $username;
        }
        if ($displayName === '' || mb_strlen($displayName) > 255) {
            throw new InvalidArgumentException('Enter a display name no longer than 255 characters.');
        }
        if (preg_match('/[\x00-\x1F\x7F]/u', $displayName)) {
            throw new InvalidArgumentException('The display name contains unsupported characters.');
        }

        $position = trim((string) ($payload['position'] ?? ''));
        if (!in_array($position, self::POSITIONS, true)) {
            throw new InvalidArgumentException('Choose a valid ERC Tools position.');
        }

        $active = filter_var($payload['active'] ?? true, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
        if ($active === null) {
            throw new InvalidArgumentException('Choose whether the account should be active.');
        }

        $password = (string) ($payload['password'] ?? '');
        if ($creating || $password !== '') {
            PasswordCredentials::validate($password);
        }

        $observerModules = $position === 'Observer'
            ? ObserverAccess::normaliseModules($payload['observer_modules'] ?? []) : [];
        $observerMessageActions = $position === 'Observer'
            ? ObserverAccess::normaliseMessageActions($payload['observer_message_actions'] ?? []) : [];
        if ($observerMessageActions !== [] && !in_array('messages', $observerModules, true)) {
            throw new InvalidArgumentException('Enable Private Messaging before granting its actions.');
        }
        $observerWriteModules = $position === 'Observer'
            ? ObserverAccess::normaliseWriteModules($payload['observer_write_modules'] ?? ($observerMessageActions !== [] ? ['messages'] : []), $observerModules) : [];
        if ($observerMessageActions !== [] && !in_array('messages', $observerWriteModules, true)) {
            throw new InvalidArgumentException('Choose Write for Private Messaging before granting its actions.');
        }

        return [
            'username' => $username,
            'display_name' => $displayName,
            'position' => $position,
            'observer_modules' => $observerModules,
            'observer_write_modules' => $observerWriteModules,
            'observer_message_actions' => $observerMessageActions,
            'active' => $active,
            'password' => $password,
        ];
    }

    private function passwordRecord(string $password): array
    {
        return PasswordCredentials::create($password);
    }

    private function audit(string $action, int $targetUserId, array $input, bool $passwordChanged, array $actor): void
    {
        $this->db->prepare(
            'INSERT INTO hub_account_audit
                (action, target_user_id, target_username, display_name, position, active,
                 password_changed, observer_modules, actor_user_id, actor_username)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $action,
            $targetUserId,
            $input['username'],
            $input['display_name'],
            $input['position'],
            $input['active'] ? 1 : 0,
            $passwordChanged ? 1 : 0,
            implode(',', array_merge(
                $input['observer_modules'],
                array_map(static fn (string $module): string => 'write:' . $module, $input['observer_write_modules']),
                array_map(static fn (string $action): string => 'messages:' . $action, $input['observer_message_actions'])
            )),
            (int) $actor['id'],
            (string) $actor['username'],
        ]);
    }

    private function assertAdministrator(array $actor): void
    {
        if (($actor['position'] ?? '') !== 'Administrator') {
            throw new RuntimeException('Only Administrators can use the Account Creator.');
        }
    }
}
