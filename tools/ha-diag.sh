#!/bin/sh
# Checks the REST API on the server (why /api/v1/<path> is not rewritten, and a call with a token) and prints a report.
# It never prints the token. Run from the app folder:  sh tools/ha-diag.sh [https://your.site/path]
# With an existing token file (a line "Authorization: Bearer wefo_…"): WEFO_TOKEN_FILE=$HOME/wefo-token.txt sh tools/ha-diag.sh
BASE="${1:-https://apps.santono.gr/forecast}"
DIR="$(cd "$(dirname "$0")/.." && pwd)"
TOK="${WEFO_TOKEN_FILE:-$HOME/wefo-token.txt}"

echo "=== app folder: $DIR"
echo "=== modules"
apache2ctl -M 2>/dev/null | grep -Ei 'rewrite|php|fcgi|proxy_fcgi' || echo "(apache2ctl -M gave nothing)"
echo "=== AllowOverride / Alias / Directory / DocumentRoot in the Apache configuration"
grep -RnEi 'AllowOverride|^\s*Alias|<Directory|DocumentRoot|ServerName|CGIPassAuth' \
    /etc/apache2/apache2.conf /etc/apache2/sites-enabled/ /etc/apache2/conf-enabled/ 2>/dev/null | grep -v '^\s*#'
echo "=== api/v1/.htaccess present"
ls -l "$DIR/api/v1/.htaccess"
echo "=== calls (status code)"
for p in api/v1/health api/v1/index.php/health data/wefo.sqlite; do
    printf '%-28s %s\n' "$p" "$(curl -s -o /dev/null -w '%{http_code}' -m 20 "$BASE/$p")"
done
echo "=== Apache error log, last lines (after the calls above)"
sudo tail -n 8 /var/log/apache2/error.log 2>/dev/null
for f in /var/log/apache2/*error*.log; do [ "$f" = /var/log/apache2/error.log ] || { echo "--- $f"; sudo tail -n 5 "$f"; }; done

echo "=== token"
if [ ! -s "$TOK" ]; then
    echo "no token file at $TOK: create one with"
    echo "  sudo -u www-data php tools/api-token.php <admin-user> home-assistant /tmp/wefo-tok"
    echo "  sudo install -o \"\$USER\" -m 600 /tmp/wefo-tok/wefo-token.txt \$HOME/wefo-token.txt"
    echo "  sudo install -o \"\$USER\" -m 600 /tmp/wefo-tok/ha-secrets.yaml \$HOME/wefo-ha-secrets.yaml && sudo rm -rf /tmp/wefo-tok"
    exit 0
fi
echo "token file: $TOK ($(wc -c < "$TOK") bytes, starts with: $(cut -c1-27 "$TOK")…)"
for q in "start=1" "start=0&location=%CE%A0%CE%AC%CF%84%CF%81%CE%B1"; do
    for p in api/v1/forecast/summary api/v1/index.php/forecast/summary; do
        echo "--- $p?$q"
        curl -s -m 60 -H @"$TOK" -w '\n[HTTP %{http_code}]\n' "$BASE/$p?$q" | sed -n 's/.*"summary":"\([^"]*\)".*/summary: \1/p; s/.*"error":"\([^"]*\)".*/error: \1/p; /^\[HTTP/p'
    done
done
