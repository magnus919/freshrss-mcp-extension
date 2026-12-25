#!/bin/sh
# This script runs INSIDE a disposable FreshRSS 1.31.1 Docker image, network none.
set -eu
cd /var/www/FreshRSS
php cli/prepare.php
php cli/do-install.php --default-user=alice --db-type=sqlite --api-enabled --base-url=http://localhost:8090
php cli/create-user.php --user=alice --password=local-only-secret --api-password=local-only-api-secret --no-default-feeds
cp -R /tmp/test/xExtension-MCP extensions/
php -r '$p="data/config.php"; $c=require $p; $c["extensions_enabled"]["MCP"]=true; file_put_contents($p,"<?php return ".var_export($c,true).";");'
export FRSS_EVENT_TEST_FIXTURE=1
export FRESHRSS_MCP_EVENTS_CALLBACK_HOSTS=receiver.example.com
export FRESHRSS_MCP_EVENTS_ENABLED=0
php -S 127.0.0.1:8090 -t p >/tmp/php-server.log 2>&1 &
pid=$!
trap 'kill "$pid" 2>/dev/null || true' EXIT
sleep 1
php /tmp/test/tests/events_integration.php || { cat /tmp/php-server.log; exit 1; }
kill "$pid"
wait "$pid" || true
export FRESHRSS_MCP_EVENTS_ENABLED=1
php -S 127.0.0.1:8090 -t p >/tmp/php-server.log 2>&1 &
pid=$!
sleep 1
php /tmp/test/tests/events_integration.php || { cat /tmp/php-server.log; exit 1; }
