#!/bin/bash
set -euo pipefail
umask 077
cd '/home/sam/.erc-hub-upload/rota-history-approved-1793976973'
sha256sum -c files.sha256 >&2
/usr/bin/php preflight-rota-history-import.php /etc/erc-hub/config.php '/home/sam/Desktop/ERC Files/server/server_config.json' review-approved.json 3a8d5fe1e8c5adc4c3e7a1324fcdf985ba64babe8db953466d9b7563fd46cea3
/usr/bin/php run-rota-history-import.php --dry-run /etc/erc-hub/config.php review-approved.json 3a8d5fe1e8c5adc4c3e7a1324fcdf985ba64babe8db953466d9b7563fd46cea3