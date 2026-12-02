#!/bin/bash
# Start the portable MariaDB server used for local testing of the shop.
set -u
ROOT=$(cd "$(dirname "$0")/.." && pwd)
MB=$ROOT/tools/mariadb-11.4.4-linux-systemd-x86_64
DATA=$ROOT/dbdata
LOG=$ROOT/dbdata/mariadb.log
SOCK=$ROOT/dbdata/mysqld.sock
PID=$ROOT/dbdata/mysqld.pid

if [ -f "$PID" ] && kill -0 "$(cat "$PID")" 2>/dev/null; then
  echo "already running (pid $(cat "$PID"))"
  exit 0
fi

setsid nohup "$MB/bin/mariadbd" \
  --no-defaults \
  --basedir="$MB" \
  --datadir="$DATA" \
  --port=3307 \
  --bind-address=127.0.0.1 \
  --socket="$SOCK" \
  --pid-file="$PID" \
  --log-error="$LOG" \
  --skip-name-resolve \
  >/dev/null 2>&1 &

for i in $(seq 1 60); do
  if "$MB/bin/mariadb-admin" --no-defaults --socket="$SOCK" -u root ping >/dev/null 2>&1; then
    echo "ready on 127.0.0.1:3307"
    exit 0
  fi
  sleep 1
done
echo "did not start; last log lines:"
tail -30 "$LOG"
exit 1
