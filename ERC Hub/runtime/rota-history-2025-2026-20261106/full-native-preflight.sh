#!/bin/bash
set -euo pipefail
cd '/home/sam/.erc-hub-upload/rota-history-full-rehearsal-1793974711'
sha256sum -c files.sha256 >&2
/usr/bin/php preflight-rota-history-import.php /etc/erc-hub/config.php '/home/sam/Desktop/ERC Files/server/server_config.json' review-preview.json 876f3508387ae86b5b9e2b0e339ca372031aeefdce5cdda6b9ad5918ccb895f8