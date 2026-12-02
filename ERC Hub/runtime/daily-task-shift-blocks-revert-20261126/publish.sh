#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
[[ $1 =~ ^/tmp/erc-revert-shift-blocks-[A-Za-z0-9]{10}$ ]]
[[ $2 =~ ^[a-f0-9]{64}$ && $3 =~ ^[a-f0-9]{64}$ ]]
readonly upload="$1" release_hash="$2" base_hash="$3"
readonly target=/var/www/erc app_config=/etc/erc-hub/config.php
readonly admin_config='/home/sam/Desktop/ERC Files/server/server_config.json'
readonly support=runtime/daily-task-shift-blocks-revert-20261126
readonly -a files=(database/schema.sql src/RotaRepository.php src/DailyTaskRepository.php src/DailyTaskRoutes.php src/PortalSettingsRepository.php src/EmployeeShiftRepository.php src/EmployeeShiftRoutes.php views/admin-employee-shifts.php views/daily-tasks.php public/assets/daily-tasks.js public/assets/daily-tasks.css public/assets/employee-shifts.js public/assets/employee-shifts.css)
readonly -a removed=(src/RotaShiftBlocks.php database/migrations/20261126-daily-task-shift-blocks.sql)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/revert-daily-task-shift-blocks-20261126-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
for name in release.tar base.sha256; do install -m 0600 "$upload/$name" "$backup/$name"; done
(cd "$backup"; printf '%s  %s\n' "$release_hash" release.tar "$base_hash" base.sha256 | sha256sum -c --strict -)
(cd "$target"; sha256sum -c --strict "$backup/base.sha256")
for file in "${files[@]}" "${removed[@]}"; do
  [[ -f "$target/$file" && ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
done
origin health >/dev/null
php-fpm8.5 -t
tar -xf "$backup/release.tar" --no-same-owner -C "$release"
for file in "${files[@]}" "$support/restore-schedules.php"; do
  [[ -f "$release/$file" && ! -L "$release/$file" ]]
  if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file"; fi
done
/usr/bin/php "$release/tests/test_daily_tasks.php" "$release" "$app_config" "$admin_config"

declare -a staged=() replaced=()
rollback_files() {
  status=$?
  trap - ERR
  set +e
  restore_failed=0
  for ((index = ${#replaced[@]} - 1; index >= 0; index--)); do
    file="${replaced[$index]}"
    restore=$(mktemp "$target/${file%/*}/.revert-block-restore-XXXXXX") &&
      cp -a -- "$backup/original/$file" "$restore" &&
      mv -T -- "$restore" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'File rollback attempted. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback_files ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.revert-shift-blocks-XXXXXX")
  install -d -m 0700 "$backup/original/${file%/*}"
  cp -a -- "$target/$file" "$backup/original/$file"
  cp -a -- "$target/$file" "${staged[$index]}"
  cat "$release/$file" > "${staged[$index]}"
done
for index in "${!files[@]}"; do
  mv -T -- "${staged[$index]}" "$target/${files[$index]}"
  replaced+=("${files[$index]}")
done
systemctl reload php8.5-fpm.service
for file in "${files[@]}"; do cmp "$target/$file" "$release/$file"; done
for asset in daily-tasks.js daily-tasks.css employee-shifts.js employee-shifts.css; do
  version=$(stat -c '%Y-%s' "$target/public/assets/$asset")
  origin "assets/$asset?v=$version" > "$backup/served-$asset"
  cmp "$backup/served-$asset" "$release/public/assets/$asset"
done
env ERC_HUB_CONFIG="$app_config" /usr/bin/php "$release/$support/restore-schedules.php" "$backup/shift-block-state.json"

# After the settings transaction commits, the restored code works with either schema.
trap 'printf "Shift-block database cleanup failed. Backup: %s\n" "$backup" >&2' ERR
/usr/bin/php "$release/deploy/server/apply-schema.php" "$admin_config" "$release/$support/rollback-schema.sql" "$backup/before-schema-cleanup.sql"
[[ -s "$backup/before-schema-cleanup.sql" && -s "$backup/shift-block-state.json" ]]
for file in "${removed[@]}"; do
  install -d -m 0700 "$backup/original/${file%/*}"
  mv -T -- "$target/$file" "$backup/original/$file"
done
/usr/bin/php "$release/tests/test_daily_tasks.php" "$target" "$app_config" "$admin_config" --installed
runuser -u www-data -- env ERC_HUB_CONFIG=/etc/erc-hub/config.php php <<'PHP'
<?php
require '/var/www/erc/src/bootstrap.php';
$db = hub_db();
$db->exec('START TRANSACTION READ ONLY');
$active = $db->query("SELECT COUNT(*) FROM hub_daily_task_rules WHERE
    JSON_VALUE(schedule_json, '$.frequency') = 'shift_block' OR JSON_EXISTS(schedule_json, '$.block_series')
    OR JSON_EXISTS(schedule_json, '$.block_lengths')")->fetchColumn();
if ((int) $active || (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='rota_planned_shift_cells'")->fetchColumn()
    || (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='hub_daily_tasks'
      AND COLUMN_NAME IN ('block_key','block_starts_on','block_ends_on','regular_rule_id')")->fetchColumn()) {
    throw new RuntimeException('Shift block data or schema pieces are still installed.');
}
$index = $db->query("SELECT INDEX_NAME, COLUMN_NAME FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='hub_daily_tasks' AND SEQ_IN_INDEX=1
      AND INDEX_NAME IN ('uq_daily_task_occurrence','uq_daily_task_shared_occurrence')")->fetchAll(PDO::FETCH_KEY_PAIR);
if (count($index) !== 2 || array_diff($index, ['rule_id'])) {
    throw new RuntimeException('Original recurring task indexes could not be verified.');
}
$user = $db->query("SELECT id, position FROM users WHERE position='Administrator' AND active=1 ORDER BY id LIMIT 1")->fetch();
$user += (new ERCHub\PermissionRepository($db))->flagsFor($user);
$dailyTasksData = hub_daily_tasks()->board($user, null, 'recurring');
ob_start();
require '/var/www/erc/views/daily-tasks.php';
$html = ob_get_clean();
foreach (['value="daily"', 'value="weekly"', 'value="monthly"'] as $option) {
    if (!str_contains($html, $option)) throw new RuntimeException('A normal recurring option is missing.');
}
if (str_contains($html, 'value="shift_block"') || str_contains($html, 'data-daily-block-assignment')) {
    throw new RuntimeException('Shift block controls still render in Daily Tasks.');
}
$activeTab = 'shifts';
$adminData = ['employee_shifts' => hub_employee_shifts()->overview($user)];
ob_start();
require '/var/www/erc/views/admin-employee-shifts.php';
$html = ob_get_clean();
if (!str_contains($html, 'Default Working Hours') || str_contains($html, 'data-employee-shift-blocks')) {
    throw new RuntimeException('Admin Shifts did not return to its previous layout.');
}
$db->rollBack();
echo "Recurring options, Admin Shifts and original database constraints verified.\n";
PHP
origin health
trap - ERR
printf '\nLast-shift-of-block feature reverted. Backup: %s\n' "$backup"
