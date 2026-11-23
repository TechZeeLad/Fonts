#!/bin/sh
set -e
DATA=/var/www/html/data
mkdir -p "$DATA" "$DATA/import"
# app data belongs to www-data; the drop-in folder is left alone so you can still delete what you copied into it
chown www-data:www-data "$DATA"
find "$DATA" -mindepth 1 -path "$DATA/import" -prune -o -exec chown www-data:www-data {} +
chmod 0777 "$DATA/import"
# first run: seed the Alata font and create the admin account (password is printed once to the log)
su -s /bin/sh www-data -c "php /var/www/html/bin/seed.php" || true
# drop-in fonts: add whatever was copied into data/import/ (once now, then keep watching it)
su -s /bin/sh www-data -c "php /var/www/html/bin/import.php" || true
(
  while true; do
    sleep "${TZL_IMPORT_INTERVAL:-30}"
    su -s /bin/sh www-data -c "php /var/www/html/bin/import.php" >>/proc/1/fd/1 2>&1 || true
  done
) &
exec docker-php-entrypoint "$@"
