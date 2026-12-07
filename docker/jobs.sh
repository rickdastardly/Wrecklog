#!/bin/sh
# The three cron jobs, without needing cron. Each job locks itself, so overlaps are skipped.
cd /var/www/wrecklog
i=0
while true; do
  php cron/feed.php 55 >/dev/null 2>&1 &
  php cron/history.php 55 >/dev/null 2>&1 &
  if [ $((i % 15)) -eq 0 ]; then php cron/sync.php >/dev/null 2>&1 & fi
  i=$((i + 1))
  sleep 60
done
