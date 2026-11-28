#!/bin/sh
# Lets Apache apply the app's .htaccess files: the rewrite of api/v1/ (FileInfo) and the "Require all denied" of data/ (AuthConfig),
# and passes the Authorization header to PHP. Run once, as root, from the app folder:  sudo sh tools/apache-api.sh
set -e
DIR="$(cd "$(dirname "$0")/.." && pwd)"
CONF=/etc/apache2/conf-available/wefo-api.conf
cat > "$CONF" <<EOF
# WeFO ($DIR): the .htaccess files need FileInfo (RewriteEngine / RewriteRule in api/v1/) and AuthConfig (Require in data/)
<Directory $DIR>
    AllowOverride FileInfo AuthConfig
    CGIPassAuth On
</Directory>
EOF
echo "written: $CONF"
a2enmod -q rewrite
a2enconf -q wefo-api
apache2ctl configtest
systemctl reload apache2
echo "Apache reloaded."
