#!/bin/bash
set -e

export PORT="${PORT:-80}"

echo "Starting deployment scripts..."

# Cache configuration, routes, and views for production performance
echo "Caching configuration..."
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Ensure storage symlink exists if needed
php artisan storage:link || true

# Run database migrations safely in production
echo "Running migrations..."
php artisan migrate --force

# Optionally start a background queue worker inside single-container deployments
if [ "${RUN_QUEUE_WORKER:-false}" = "true" ]; then
    echo "Starting background queue worker..."
    php artisan queue:work --tries=3 --sleep=3 &
fi

echo "Starting Apache on port ${PORT}..."
# Start the main apache server (must be the last command)
exec apache2-foreground
