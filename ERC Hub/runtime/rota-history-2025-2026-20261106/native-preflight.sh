#!/bin/bash
set -euo pipefail
cd '/home/sam/.erc-hub-upload/rota-history-native-1793974015'
sha256sum -c files.sha256 >&2
/usr/bin/php preflight-rota-history-import.php /etc/erc-hub/config.php '/home/sam/Desktop/ERC Files/server/server_config.json' native-test-fixture.json f0f45939d45dc2967afa34d9f5a188866f4eb8b2dd5595a54480e9869c1377bf