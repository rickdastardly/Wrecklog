#!/bin/sh
# web: run Apache.   jobs: run the background jobs (live feed, history import, sync).
set -e
mkdir -p /var/www/wrecklog/data/sessions
chown -R www-data:www-data /var/www/wrecklog/data
# the code folder is mounted from the host so updates from Site admin land there; let PHP write to it
# (on Windows hosts this is a no-op, which is fine: those folders are writable already)
chown -R www-data:www-data $(ls -d /var/www/wrecklog/* /var/www/wrecklog/.[!.]* 2>/dev/null | grep -v '/data$') 2>/dev/null || true
case "$1" in
  web)  exec apache2-foreground ;;
  jobs) exec su -s /bin/sh www-data -c /var/www/wrecklog/docker/jobs.sh ;;
  *)    exec "$@" ;;
esac
