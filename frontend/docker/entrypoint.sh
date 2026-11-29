#!/bin/sh
set -eu

: "${PORT:=8080}"
: "${API_URL:=/api}"

cat > /usr/share/nginx/html/runtime-config.js <<EOF
window.__BOARDEASE_CONFIG__ = { apiUrl: "${API_URL}" };
EOF

envsubst '${PORT}' < /etc/nginx/templates/default.conf.template > /etc/nginx/conf.d/default.conf
exec nginx -g 'daemon off;'
