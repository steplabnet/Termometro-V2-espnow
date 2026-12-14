#!/bin/sh
# Monthly refresh of DB-IP's free "IP to Country Lite" database (CC BY 4.0),
# used by visite_lib.php to show visitors' country. On the server it lives
# in /home/meteo/geo and runs as meteo from /etc/cron.d/meteo-geoip.
set -eu
DIR=/home/meteo/geo
mkdir -p "$DIR"
cd "$DIR"
for M in "$(date +%Y-%m)" "$(date -d '-1 month' +%Y-%m)"; do
  if curl -sfL --max-time 300 -o new.mmdb.gz "https://download.db-ip.com/free/dbip-country-lite-$M.mmdb.gz"; then
    gunzip -f new.mmdb.gz
    if [ "$(stat -c %s new.mmdb)" -gt 1000000 ]; then
      mv new.mmdb dbip-country-lite.mmdb
      echo "geoip: $M"
      exit 0
    fi
  fi
done
rm -f new.mmdb new.mmdb.gz
echo "geoip: download failed" >&2
exit 1
