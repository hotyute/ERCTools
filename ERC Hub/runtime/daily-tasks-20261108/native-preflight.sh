#!/bin/bash
set -euo pipefail
umask 077
cd '/home/sam/.erc-hub-upload/daily-tasks-preflight-1794167939'
printf '%s  %s\n' '7d3f6666f6e3f55c7b2af69e8e5251a63e9318ebd77a555891f05370566e82de' 'daily-tasks-native.tar' | sha256sum -c -
stage=$(mktemp -d /var/backups/erc-hub/patches/daily-tasks-preflight-XXXXXX)
tar -xf daily-tasks-native.tar --no-same-owner -C "$stage"
for file in Database.php ObserverAccess.php RotaTextSizes.php; do install -m 0600 "/var/www/erc/src/$file" "$stage/src/$file"; done
/usr/bin/php "$stage/tests/test_daily_tasks.php" "$stage" /etc/erc-hub/config.php '/home/sam/Desktop/ERC Files/server/server_config.json'