#!/bin/bash
# Start the shop locally with PHP's built-in server (port 3001).
set -u
ROOT=$(cd "$(dirname "$0")/.." && pwd)
PHP=$ROOT/tools/phpbulk/php
PORT=3001
LOG=$ROOT/web.log

if [ -f "$ROOT/web.pid" ] && kill -0 "$(cat "$ROOT/web.pid")" 2>/dev/null; then
  echo "already running (pid $(cat "$ROOT/web.pid"))"
  exit 0
fi

cd "$ROOT" || exit 1
setsid nohup "$PHP" \
  -d display_errors=0 -d log_errors=1 -d error_log="$ROOT/web-php-errors.log" \
  -S 0.0.0.0:$PORT -t universal-ecommerce/public_html tools/router.php \
  >"$LOG" 2>&1 &
echo $! > "$ROOT/web.pid"

for i in $(seq 1 40); do
  if [ "$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/" 2>/dev/null)" != "000" ]; then
    echo "ready on 0.0.0.0:$PORT (pid $(cat "$ROOT/web.pid"))"
    exit 0
  fi
  sleep 0.5
done
echo "did not start; log:"
tail -30 "$LOG"
exit 1
