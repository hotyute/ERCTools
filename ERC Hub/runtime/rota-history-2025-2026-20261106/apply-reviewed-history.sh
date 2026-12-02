#!/bin/bash
set -euo pipefail
umask 077
exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
cd '/home/sam/.erc-hub-upload/rota-history-approved-1793976973'
sha256sum -c files.sha256 >&2
for file in RotaHistoryImport.php RotaWorkbookImport.php run-rota-history-import.php backup-rota-history.php verify-rota-history-import.php; do /usr/bin/php -l "$file" >/dev/null; done
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
origin health >health-before.json
/usr/bin/php run-rota-history-import.php --dry-run /etc/erc-hub/config.php review-approved.json 3a8d5fe1e8c5adc4c3e7a1324fcdf985ba64babe8db953466d9b7563fd46cea3 >dry-run-before-apply.json
/usr/bin/php -r '$r=json_decode(file_get_contents($argv[1]),true,64,JSON_THROW_ON_ERROR);foreach(["source_cells"=>2724,"shifts_added"=>2361,"text_cells_added"=>309,"preserved_existing_cells"=>54,"approved_conflicts_updated"=>0,"day_notes_added"=>37,"temporary_periods_added"=>51,"historical_staff_created"=>0] as $k=>$v)if(($r[$k]??null)!==$v)throw new RuntimeException("The reviewed import counts changed: ".$k);' dry-run-before-apply.json
mkdir -m 0700 '/var/backups/erc-hub/rota-history-20261106-1793977179'
/usr/bin/php backup-rota-history.php '/home/sam/Desktop/ERC Files/server/server_config.json' '/var/backups/erc-hub/rota-history-20261106-1793977179/before-import.sql' | tee backup-result.json
/usr/bin/php run-rota-history-import.php --apply /etc/erc-hub/config.php review-approved.json 3a8d5fe1e8c5adc4c3e7a1324fcdf985ba64babe8db953466d9b7563fd46cea3 | tee apply-result.json
/usr/bin/php verify-rota-history-import.php /etc/erc-hub/config.php review-approved.json live-before.json 3a8d5fe1e8c5adc4c3e7a1324fcdf985ba64babe8db953466d9b7563fd46cea3 | tee verification-result.json
/usr/bin/php run-rota-history-import.php --dry-run /etc/erc-hub/config.php review-approved.json 3a8d5fe1e8c5adc4c3e7a1324fcdf985ba64babe8db953466d9b7563fd46cea3 >idempotence-result.json
/usr/bin/php -r '$r=json_decode(file_get_contents($argv[1]),true,64,JSON_THROW_ON_ERROR);if(!($r["already_imported"]??false))throw new RuntimeException("The committed import marker was not retained.");' idempotence-result.json
origin health | tee health-after.json