#!/bin/sh
# web: run Apache.   jobs: run the background jobs (live feed, history import, sync).
set -e
mkdir -p /var/www/wrecklog/data/sessions
chown -R www-data:www-data /var/www/wrecklog/data
# The code folder is mounted from the host. Only the jobs container installs updates from Site admin, so only it may
# write there; the web server gets it read-only (docker-compose.yml). .env is left as it is: settings arrive as
# environment variables, so PHP never needs to read or write the file.
# (On Windows hosts the ownership changes are a no-op, which is fine.)
if [ "$1" = "jobs" ]; then
  chown -R www-data:www-data $(ls -d /var/www/wrecklog/* /var/www/wrecklog/.[!.]* 2>/dev/null | grep -v -e '/data$' -e '/\.env$') 2>/dev/null || true
fi
case "$1" in
  web)  exec apache2-foreground ;;
  jobs) exec su -s /bin/sh www-data -c /var/www/wrecklog/docker/jobs.sh ;;
  *)    exec "$@" ;;
esac
