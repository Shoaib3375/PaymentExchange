# 🐳 Docker Quick Start Guide

## For Windows Users

### Step 1: Initial Setup

```bash
# From project root, run:
.\scripts\docker-setup.bat
```

Or use Make commands (if you have make installed):

```bash
make setup-windows
```

### Step 2: Start Development

```bash
docker-compose up -d
```

### Step 3: Access Services

- **Backend API**: http://localhost:8000
- **Frontend**: http://localhost:3000
- **Email Testing**: http://localhost:8025

---

## For Linux/Mac Users

### Step 1: Initial Setup

```bash
chmod +x ./scripts/docker-setup.sh
./scripts/docker-setup.sh
```

Or use Make commands:

```bash
make setup
```

### Step 2: Start Development

```bash
docker-compose up -d
```

### Step 3: Access Services

- **Backend API**: http://localhost:8000
- **Frontend**: http://localhost:3000
- **Email Testing**: http://localhost:8025

---

## Useful Docker Compose Commands

```bash
# View status of all services
docker-compose ps

# View logs (all services)
docker-compose logs -f

# View specific service logs
docker-compose logs -f app
docker-compose logs -f frontend
docker-compose logs -f db

# Stop services
docker-compose down

# Stop services and remove volumes (WARNING: deletes data)
docker-compose down -v

# Restart services
docker-compose restart

# Rebuild images
docker-compose build --no-cache
```

---

## Useful Make Commands

```bash
make help           # Show all available commands
make up             # Start services
make down           # Stop services
make logs           # View logs
make shell          # Open Tinker shell
make migrate        # Run migrations
make seed           # Seed database
make test           # Run tests
make cache-clear    # Clear all caches
make clean          # Remove containers and volumes
```

---

## Useful Artisan Commands

```bash
# Run inside the container
docker-compose exec app php artisan {command}

# Examples:
docker-compose exec app php artisan migrate
docker-compose exec app php artisan tinker
docker-compose exec app php artisan queue:work
docker-compose exec app php artisan test
```

---

## Troubleshooting

### Services won't start

```bash
# Check Docker daemon
docker ps

# Check logs
docker-compose logs

# Try rebuilding
docker-compose build --no-cache
docker-compose up -d
```

### Database connection error

```bash
# Check if database is ready
docker-compose logs db

# Manually test connection
docker-compose exec db psql -U root -d paymentexchange
```

### Port already in use

```bash
# Find what's using the port (example: 8000)
netstat -ano | findstr :8000  # Windows
lsof -i :8000                 # Mac/Linux

# Change port in docker-compose.yml or .env
# APP_PORT=8001
```

### Permission issues

```bash
docker-compose exec app chown -R www-data:www-data /app/storage
docker-compose exec app chmod -R 755 /app/storage
```

---

## Project Structure

```
PaymentExchange/
├── app/                      # Laravel backend code
├── frontend/                 # Next.js frontend
├── database/                 # Migrations and seeders
├── .docker/                  # Docker config files
│   ├── php/
│   ├── nginx/
│   └── supervisor/
├── docker-compose.yml        # Docker Compose configuration
├── Dockerfile               # Multi-stage Dockerfile
├── .env.docker              # Docker environment example
├── DOCKER.md                # Full Docker documentation
└── scripts/
    ├── docker-setup.sh      # Linux/Mac setup script
    └── docker-setup.bat     # Windows setup script
```

---

## Environment Variables

Key variables in `.env`:

```env
# App
APP_NAME=PaymentExchange
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8000

# Database
DB_CONNECTION=pgsql
DB_HOST=db
DB_PORT=5432
DB_DATABASE=paymentexchange
DB_USERNAME=root
DB_PASSWORD=secret

# Redis
REDIS_HOST=redis
REDIS_PORT=6379

# Queue and Cache
QUEUE_CONNECTION=redis
CACHE_STORE=redis

# Mail
MAIL_HOST=mailpit
MAIL_PORT=1025
```

---

## Services Overview

| Service | Port | Purpose |
|---------|------|---------|
| **app** | 8000 | Laravel backend + Nginx |
| **db** | 5432 | PostgreSQL database |
| **redis** | 6379 | Cache & queue store |
| **frontend** | 3000 | Next.js dev server |
| **mailpit** | 8025 | Email testing UI |

---

## Development Workflow

### Backend Development

1. Edit PHP files in `app/` directory
2. Changes are hot-reloaded (files are mounted as volumes)
3. Run migrations: `docker-compose exec app php artisan migrate`
4. View logs: `docker-compose logs -f app`

### Frontend Development

1. Edit files in `frontend/` directory
2. Next.js dev server reloads automatically
3. View logs: `docker-compose logs -f frontend`

### Database Changes

```bash
# Create migration
docker-compose exec app php artisan make:migration create_users_table

# Run migrations
docker-compose exec app php artisan migrate

# Rollback
docker-compose exec app php artisan migrate:rollback
```

---

## Performance Tips

1. **Use WSL2 on Windows** for better performance
2. **Allocate sufficient resources** to Docker (4GB+ RAM recommended)
3. **Use volume mounting** for code directories
4. **Enable BuildKit** for faster builds: `export DOCKER_BUILDKIT=1`

---

## Next Steps

- Read full documentation: See `DOCKER.md`
- Check `.env.docker` for all available configuration options
- Review `docker-compose.yml` for service definitions
- Check `.docker/` folder for detailed service configurations

---

## Getting Help

If something goes wrong:

1. Check logs: `docker-compose logs`
2. Review `DOCKER.md` for detailed troubleshooting
3. Ensure Docker is running and has enough resources
4. Try clean rebuild: `docker-compose down -v && docker-compose build --no-cache`

---

Happy coding! 🚀
