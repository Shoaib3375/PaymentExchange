#!/bin/bash
set -e

echo "Starting Laravel application setup..."

# Function to wait for service with timeout
wait_for_service() {
    local host=$1
    local port=$2
    local service_name=$3
    local max_attempts=30
    local attempt=1
    
    while [ $attempt -le $max_attempts ]; do
        if nc -z "$host" "$port" 2>/dev/null; then
            echo "$service_name is ready!"
            return 0
        fi
        echo "Waiting for $service_name ($attempt/$max_attempts)..."
        sleep 2
        attempt=$((attempt + 1))
    done
    
    echo "Warning: Could not connect to $service_name after $max_attempts attempts"
    return 1
}

# Wait for database to be ready (only if db service exists)
if getent hosts db >/dev/null 2>&1; then
    echo "Database primary detected, waiting for connection..."
    wait_for_service db 5432 "database primary" || echo "Continuing without database connection..."
else
    echo "No database service detected in network, skipping database wait..."
fi

# Wait for read replicas if configured
if getent hosts db-replica-1 >/dev/null 2>&1; then
    echo "Replica 1 detected, waiting..."
    wait_for_service db-replica-1 5432 "db-replica-1" || echo "Replica 1 not ready — continuing anyway"
fi

if getent hosts db-replica-2 >/dev/null 2>&1; then
    echo "Replica 2 detected, waiting..."
    wait_for_service db-replica-2 5432 "db-replica-2" || echo "Replica 2 not ready — continuing anyway"
fi

# Wait for Redis to be ready (only if redis service exists)
if getent hosts redis >/dev/null 2>&1; then
    echo "Redis service detected, waiting for connection..."
    wait_for_service redis 6379 "Redis" || echo "Continuing without Redis connection..."
else
    echo "No Redis service detected in network, skipping Redis wait..."
fi

# Clear caches (with error handling)
echo "Clearing Laravel caches..."
php artisan config:clear || echo "Could not clear config cache"
php artisan cache:clear || echo "Could not clear application cache"
php artisan view:clear || echo "Could not clear view cache"

# Generate application key only if not already set
if [ -z "${APP_KEY}" ] || [ "${APP_KEY}" = "SomeRandomStringOf32CharsMinimum!!" ]; then
    echo "Generating application key..."
    php artisan key:generate --force
else
    echo "APP_KEY already set, skipping key:generate."
fi

# Run database migrations (only if database is available)
if getent hosts db >/dev/null 2>&1; then
    echo "Running database migrations..."
    php artisan migrate --force || echo "Could not run migrations"
    echo "Publishing Horizon assets..."
    php artisan horizon:publish || echo "Could not publish Horizon assets"
else
    echo "Skipping migrations (no database service available)"
fi

# Create storage symlink only if it doesn't already exist
if [ ! -L "/app/public/storage" ]; then
    echo "Creating storage symlink..."
    php artisan storage:link || echo "Could not create storage symlink"
else
    echo "Storage symlink already exists, skipping."
fi

# Set correct permissions
echo "Setting file permissions..."
chown -R www-data:www-data /app/storage /app/bootstrap/cache || echo "Could not set ownership"
chmod -R 755 /app/storage /app/bootstrap/cache || echo "Could not set permissions"

echo "Starting supervisord..."
exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf