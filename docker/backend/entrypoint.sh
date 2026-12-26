#!/bin/sh
set -eu

# Prepare required writable runtime directories idempotently.
# Never run migrations, seeders, admin provisioning, or destructive operations here.
mkdir -p \
    /var/www/html/storage/app/private/product-images \
    /var/www/html/storage/framework/cache/data \
    /var/www/html/storage/framework/sessions \
    /var/www/html/storage/framework/views \
    /var/www/html/storage/logs \
    /var/www/html/bootstrap/cache

exec "$@"
