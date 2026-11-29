#!/bin/sh
set -eu
umask 077
php /opt/offside/container/bootstrap.php
port="$(php -r 'require "/opt/offside/container/context.php"; echo parse_url(offside_container_origin(), PHP_URL_PORT);')"
exec php -S "0.0.0.0:$port" -t /opt/offside/.local/wordpress /opt/offside/scripts/router.php
