# Docker Setup for Payment Exchange

This project is configured to run in Docker with Laravel backend, Next.js frontend, PostgreSQL database, and Redis cache.

## Prerequisites

- Docker (version 20.10+)
- Docker Compose (version 1.29+)

## Quick Start

### 1. Initial Setup

```bash
# Copy the Docker environment file
cp .env.docker .env

# Generate a Laravel app key (if needed)
docker-compose run --rm app php artisan key:generate

# Build and start all services
docker-compose up -d
```

### 2. Access the Application

- **API/Backend**: http://localhost:8000
- **Frontend**: http://localhost:3000
- **Database Admin**: pgAdmin (optional, not included by default)
- **Mail Testing**: http://localhost:8025 (Mailpit)

### 3. Database Setup

The database is automatically migrated on container startup. To run migrations manually:

```bash
docker-compose exec app php artisan migrate
```

To seed the database:

```bash
docker-compose exec app php artisan db:seed
```

## Available Services

### app
- **PHP 8.3 FPM** with Laravel 13
- **Nginx** web server
- **Supervisor** for queue workers and scheduler
- Runs on ports `8000` (HTTP) and `9000` (FPM)

### db
- **PostgreSQL 16** database
- Default credentials: root / secret
- Database: paymentexchange
- Persisted in `db_data` volume
- Port: `5432`

### redis
- **Redis 7** cache and queue store
- Port: `6379`
- Persisted in `redis_data` volume

### mailpit
- **Mailpit** for email testing
- Web UI: http://localhost:8025
- SMTP: mailpit:1025

### frontend
- **Node.js 22** with Next.js dev server
- Port: `3000`
- Auto-reloads on file changes

## Common Commands

### Container Management

```bash
# Start all services
docker-compose up -d

# Stop all services
docker-compose down

# View logs
docker-compose logs -f

# View specific service logs
docker-compose logs -f app
docker-compose logs -f frontend
```

### Laravel Commands

```bash
# Run artisan commands
docker-compose exec app php artisan {command}

# Tinker (interactive shell)
docker-compose exec app php artisan tinker

# Run tests
docker-compose exec app php artisan test

# Clear caches
docker-compose exec app php artisan cache:clear
docker-compose exec app php artisan config:clear
```

### Database

```bash
# Access PostgreSQL
docker-compose exec db psql -U root -d paymentexchange

# Backup database
docker-compose exec db pg_dump -U root paymentexchange > backup.sql

# Restore database
docker-compose exec -T db psql -U root paymentexchange < backup.sql
```

### Frontend

```bash
# Run frontend commands
docker-compose exec frontend npm run build
docker-compose exec frontend npm run dev
```

## Environment Variables

Key environment variables are in `.env.docker`. For production, update:

- `APP_DEBUG`: Set to `false`
- `APP_ENV`: Set to `production`
- `DB_PASSWORD`: Use a strong password
- `REDIS_PASSWORD`: Set if needed
- Database credentials
- Mail configuration

## Production Considerations

### 1. Security

```bash
# Update .env with production values
APP_DEBUG=false
APP_ENV=production
APP_KEY=base64:xxxxx

# Use strong database password
DB_PASSWORD=very-strong-password-here

# Use .env.production file (don't commit to git)
```

### 2. Scaling

To run multiple queue workers:

```yaml
# In docker-compose.yml, update the laravel-queue program:
numprocs=4  # Run 4 queue workers
```

### 3. Performance

- Enable opcache: Uncomment in `.docker/php/php.ini`
- Use APCu for caching
- Set appropriate PHP limits for your workload
- Use dedicated Redis instance for production

### 4. Storage

For production file uploads, use:

```yaml
# In docker-compose.yml app service volumes:
volumes:
  - ./storage/uploads:/app/storage/app/public
```

Or configure S3/cloud storage in your Laravel config.

## Troubleshooting

### Database Connection Issues

```bash
# Check if PostgreSQL is running
docker-compose logs db

# Verify connection
docker-compose exec app php artisan db
```

### Queue Issues

```bash
# Check queue status
docker-compose exec app php artisan queue:failed
docker-compose exec app php artisan queue:retry all
```

### Memory Issues

Increase Docker memory limits in your Docker Desktop settings or docker-compose.yml:

```yaml
services:
  app:
    mem_limit: 2gb
```

### File Permissions

If you encounter permission issues:

```bash
docker-compose exec app chown -R www-data:www-data /app/storage
docker-compose exec app chmod -R 755 /app/storage
```

## Development Workflow

### Watch Mode

The frontend automatically reloads. For backend changes:

```bash
# Backend is mounted as a volume, so changes reload automatically
# For queue workers in watch mode:
docker-compose exec app php artisan queue:work --sleep=3
```

### Debugging

Enable debugging in `.env`:

```
APP_DEBUG=true
LOG_LEVEL=debug
```

View logs:

```bash
docker-compose logs -f app
```

### Testing

```bash
# Run all tests
docker-compose exec app php artisan test

# Run specific test
docker-compose exec app php artisan test tests/Unit/ExampleTest.php

# Run with coverage
docker-compose exec app php artisan test --coverage
```

## Rebuilding Images

```bash
# Rebuild after changing Dockerfile
docker-compose build

# Rebuild specific service
docker-compose build app

# Rebuild without cache
docker-compose build --no-cache
```

## Cleanup

```bash
# Remove containers, volumes, and images
docker-compose down -v

# Remove everything including orphans
docker-compose down -v --remove-orphans

# Remove specific volume
docker volume rm paymentexchange_db_data
```

## Advanced Configuration

### Using .env.production

For production deployments, create a separate `.env.production`:

```bash
cp .env.docker .env.production
# Edit with production values
```

Then run:

```bash
docker-compose --env-file .env.production up -d
```

### Custom PostgreSQL Configuration

Create `.docker/postgres/postgresql.conf` for custom settings:

```yaml
# In docker-compose.yml
services:
  db:
    volumes:
      - .docker/postgres/postgresql.conf:/etc/postgresql/postgresql.conf
    command: postgres -c config_file=/etc/postgresql/postgresql.conf
```

### SSL Configuration

For HTTPS in production:

```nginx
# In .docker/nginx/app.conf
server {
    listen 443 ssl http2;
    ssl_certificate /etc/ssl/certs/certificate.crt;
    ssl_certificate_key /etc/ssl/private/key.key;
    # ... rest of config
}
```

Mount certificates in docker-compose.yml:

```yaml
volumes:
  - ./certs:/etc/ssl/certs
```

## Performance Tips

1. **Use named volumes** for databases to improve I/O
2. **Enable BuildKit** for faster builds: `export DOCKER_BUILDKIT=1`
3. **Use .dockerignore** to exclude unnecessary files
4. **Limit container resources** to avoid system slowdown
5. **Use multistage builds** to reduce final image size

## Additional Resources

- [Docker Documentation](https://docs.docker.com/)
- [Laravel in Docker](https://laravel.com/docs/deployment)
- [Next.js Docker](https://nextjs.org/learn/nodejs-basics/getting-started-with-nextjs/what-is-nextjs)
- [PostgreSQL Container](https://hub.docker.com/_/postgres)
