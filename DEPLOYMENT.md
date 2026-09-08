# PaymentExchange — Ubuntu VM Deployment Guide

**Server:** Ubuntu 22.04/24.04  
**Specs:** 2 CPU cores, 1 GB RAM, 2 GB swap, ~7 GB disk  
**Stack:** PHP 8.4 + PostgreSQL 16 + Redis + Nginx + Supervisor + Node.js 22  
**Architecture:**
```
Internet → Nginx (port 80)
              ├── /api/*        → Laravel (PHP-FPM)
              ├── /sanctum/*    → Laravel (PHP-FPM)
              ├── /storage/*    → Laravel public storage
              └── /*            → Next.js (port 3000)
```

---

## PART 1 — SERVER SETUP

### Step 1 — Update system & install essentials

```bash
sudo apt update && sudo apt upgrade -y
sudo apt install -y curl wget git unzip zip software-properties-common
```

### Step 2 — Install PHP 8.4

```bash
sudo add-apt-repository ppa:ondrej/php -y
sudo apt update

sudo apt install -y \
  php8.4 php8.4-fpm php8.4-cli \
  php8.4-pgsql php8.4-redis php8.4-xml \
  php8.4-mbstring php8.4-curl php8.4-zip \
  php8.4-bcmath php8.4-intl php8.4-tokenizer \
  php8.4-gd php8.4-fileinfo

php -v
```

### Step 3 — Install Composer

```bash
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer
composer --version
```

### Step 4 — Install PostgreSQL 16

```bash
sudo apt install -y postgresql-16 postgresql-client-16
sudo systemctl start postgresql
sudo systemctl enable postgresql
```

Create database and user:

```bash
sudo -u postgres psql
```

```sql
CREATE DATABASE paymentexchange;
CREATE USER dbuser WITH ENCRYPTED PASSWORD 'shoaibmesta2002';
GRANT ALL PRIVILEGES ON DATABASE paymentexchange TO dbuser;
ALTER DATABASE paymentexchange OWNER TO dbuser;
\q
```

Verify:

```bash
psql -h 127.0.0.1 -U dbuser -d paymentexchange -c "\conninfo"
```

### Step 5 — Install Redis

```bash
sudo apt install -y redis-server
sudo nano /etc/redis/redis.conf
```

Find and update these lines:

```
requirepass your_redis_password
maxmemory 100mb
maxmemory-policy allkeys-lru
```

```bash
sudo systemctl restart redis
sudo systemctl enable redis
redis-cli -a your_redis_password ping
# → PONG
```

### Step 6 — Install Nginx

```bash
sudo apt install -y nginx
sudo systemctl enable nginx
```

### Step 7 — Install Node.js 22

```bash
curl -fsSL https://deb.nodesource.com/setup_22.x | sudo -E bash -
sudo apt install -y nodejs
node -v && npm -v
```

### Step 8 — Install Supervisor

```bash
sudo apt install -y supervisor
sudo systemctl enable supervisor
```

---

## PART 2 — BACKEND (Laravel)

### Step 9 — Upload the project

From local Windows machine (PowerShell):

```powershell
scp -r "E:\laravel\payments\PaymentExchange" ubuntu@<your-vm-ip>:/var/www/paymentexchange
```

Or via Git on the server:

```bash
sudo mkdir -p /var/www
cd /var/www
sudo git clone https://github.com/youruser/PaymentExchange.git paymentexchange
```

### Step 10 — Set ownership

```bash
sudo chown -R $USER:www-data /var/www/paymentexchange
sudo find /var/www/paymentexchange -type f -exec chmod 644 {} \;
sudo find /var/www/paymentexchange -type d -exec chmod 755 {} \;
sudo chmod -R 775 /var/www/paymentexchange/storage
sudo chmod -R 775 /var/www/paymentexchange/bootstrap/cache
```

### Step 11 — Configure `.env`

```bash
cd /var/www/paymentexchange
cp .env.example .env
nano .env
```

```env
APP_NAME=PaymentExchange
APP_ENV=production
APP_KEY=
APP_DEBUG=false
APP_URL=http://<your-vm-ip>

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=paymentexchange
DB_USERNAME=dbuser
DB_PASSWORD=your_strong_password

CACHE_STORE=redis
REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=your_redis_password

BROADCAST_CONNECTION=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=database

MAIL_MAILER=log
MAIL_FROM_ADDRESS=hello@yourdomain.com
MAIL_FROM_NAME=PaymentExchange

LOG_CHANNEL=stack
LOG_LEVEL=error
```

### Step 12 — Install dependencies & bootstrap

```bash
cd /var/www/paymentexchange

composer install --optimize-autoloader --no-dev

php artisan key:generate
php artisan migrate --force
php artisan db:seed --force

php artisan storage:link
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
```

### Step 13 — Configure PHP-FPM for low memory

```bash
sudo nano /etc/php/8.4/fpm/pool.d/www.conf
```

Find and update:

```ini
pm = dynamic
pm.max_children = 5
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 3
pm.max_requests = 500
```

```bash
sudo systemctl restart php8.4-fpm
```

### Step 14 — Configure Supervisor

**Queue worker** — `/etc/supervisor/conf.d/paymentexchange-queue.conf`:

```ini
[program:paymentexchange-queue]
command=php /var/www/paymentexchange/artisan queue:work redis --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=www-data
numprocs=1
redirect_stderr=true
stdout_logfile=/var/www/paymentexchange/storage/logs/queue-worker.log
stopwaitsecs=3600
```

**Scheduler** — `/etc/supervisor/conf.d/paymentexchange-scheduler.conf`:

```ini
[program:paymentexchange-scheduler]
command=php /var/www/paymentexchange/artisan schedule:work
autostart=true
autorestart=true
user=www-data
redirect_stderr=true
stdout_logfile=/var/www/paymentexchange/storage/logs/scheduler.log
```

```bash
sudo systemctl restart supervisor
sudo supervisorctl status
```

### Step 15 — Configure Nginx for Laravel only (temporary test on port 8000)

Create `/etc/nginx/sites-available/paymentexchange`:

```nginx
server {
    listen 8000;
    server_name _;
    root /var/www/paymentexchange/public;

    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;

    index index.php;
    charset utf-8;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_page 404 /index.php;

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
        fastcgi_buffer_size 128k;
        fastcgi_buffers 256 16k;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
```

```bash
sudo rm -f /etc/nginx/sites-enabled/default
sudo ln -s /etc/nginx/sites-available/paymentexchange /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

Test Laravel:

```bash
curl -I http://localhost:8000/api/v1
# → HTTP 404 with JSON headers = Laravel is working
```

---

## PART 3 — FRONTEND (Next.js)

### Step 16 — Configure frontend `.env.local`

```bash
nano /var/www/paymentexchange/frontend/.env.local
```

```env
NEXT_PUBLIC_API_BASE_URL=http://<your-vm-ip>/api/v1
API_BASE_URL_INTERNAL=http://127.0.0.1:8000/api/v1
NEXT_PUBLIC_APP_URL=http://<your-vm-ip>
```

> `NEXT_PUBLIC_*` vars are baked in at build time. Always rebuild after changing them.

### Step 17 — Build the frontend

```bash
cd /var/www/paymentexchange/frontend
npm install
npm run build
```

Copy static assets to standalone output:

```bash
cp -r /var/www/paymentexchange/frontend/.next/static \
      /var/www/paymentexchange/frontend/.next/standalone/.next/static
```

> If a `public` folder exists in frontend, also run:
> ```bash
> cp -r /var/www/paymentexchange/frontend/public \
>       /var/www/paymentexchange/frontend/.next/standalone/public
> ```

### Step 18 — Add frontend to Supervisor

Create `/etc/supervisor/conf.d/paymentexchange-frontend.conf`:

```ini
[program:paymentexchange-frontend]
command=node /var/www/paymentexchange/frontend/.next/standalone/server.js
directory=/var/www/paymentexchange/frontend/.next/standalone
autostart=true
autorestart=true
user=www-data
environment=PORT=3000,NODE_ENV=production,HOSTNAME=127.0.0.1
redirect_stderr=true
stdout_logfile=/var/www/paymentexchange/storage/logs/frontend.log
```

```bash
sudo systemctl restart supervisor
sudo supervisorctl status
```

Test Next.js:

```bash
curl -I http://localhost:3000
# → HTTP 200 = Next.js is working
```

---

## PART 4 — FINAL NGINX (port 80, both apps)

### Step 19 — Replace Nginx config

```bash
sudo tee /etc/nginx/sites-available/paymentexchange << 'EOF'
server {
    listen 80;
    server_name <your-vm-ip>;

    root /var/www/paymentexchange/public;

    # Next.js static assets
    location /_next/static/ {
        proxy_pass http://127.0.0.1:3000;
    }

    # Laravel API
    location ^~ /api/ {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ^~ /sanctum/ {
        try_files $uri $uri/ /index.php?$query_string;
    }

    # PHP-FPM
    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
        fastcgi_buffer_size 128k;
        fastcgi_buffers 256 16k;
    }

    # Laravel storage
    location ^~ /storage/ {
        alias /var/www/paymentexchange/storage/app/public/;
        add_header Cache-Control "public, max-age=31536000";
    }

    # Next.js frontend
    location / {
        proxy_pass http://127.0.0.1:3000;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection 'upgrade';
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_cache_bypass $http_upgrade;
    }
}
EOF
```

```bash
sudo nginx -t && sudo systemctl reload nginx
```

---

## PART 5 — DATABASE SEEDING

```bash
cd /var/www/paymentexchange
php artisan db:seed --force
```

Seeds created:
- Roles: `admin`, `customer`
- Permissions: `manage_users`, `manage_currencies`, etc.
- Currencies: BDT, EUR, USD-WISE, USD-VOLET, USDT-TRC20, USDT-BEP20
- Payment methods: bKash, Nagad, First Ledger Bank
- Admin user: `admin@example.com` / `password123`
- Customer user: `customer@example.com` / `password123`

**Change admin password immediately:**

```bash
php artisan tinker
```

```php
\App\Models\User::where('email', 'admin@example.com')
    ->update(['password' => bcrypt('your_new_strong_password')]);
exit
```

---

## PART 6 — CLOUDFLARE TUNNEL (Free HTTPS, no domain needed)

### Step 1 — Install cloudflared

```bash
curl -L https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-linux-amd64.deb -o cloudflared.deb
sudo dpkg -i cloudflared.deb
cloudflared --version
```

### Step 2 — Login

```bash
cloudflared tunnel login
# Opens a URL — open in browser and authorize
```

### Step 3 — Create tunnel

```bash
cloudflared tunnel create paymentexchange
# Save the tunnel ID output
```

### Step 4 — Create config

```bash
sudo mkdir -p /etc/cloudflared
sudo nano /etc/cloudflared/config.yml
```

```yaml
tunnel: <your-tunnel-id>
credentials-file: /root/.cloudflared/<your-tunnel-id>.json

ingress:
  - hostname: paymentexchange.cfargotunnel.com
    service: http://localhost:80
  - service: http_status:404
```

### Step 5 — Copy credentials & route DNS

```bash
sudo cp ~/.cloudflared/<your-tunnel-id>.json /root/.cloudflared/
cloudflared tunnel route dns paymentexchange paymentexchange.cfargotunnel.com
```

### Step 6 — Run as service

```bash
sudo cloudflared service install
sudo systemctl enable cloudflared
sudo systemctl start cloudflared
sudo systemctl status cloudflared
```

### Step 7 — Update app URLs for HTTPS

```bash
nano /var/www/paymentexchange/.env
```

```env
APP_URL=https://paymentexchange.cfargotunnel.com
```

```bash
nano /var/www/paymentexchange/frontend/.env.local
```

```env
NEXT_PUBLIC_API_BASE_URL=https://paymentexchange.cfargotunnel.com/api/v1
API_BASE_URL_INTERNAL=http://127.0.0.1:8000/api/v1
NEXT_PUBLIC_APP_URL=https://paymentexchange.cfargotunnel.com
```

Rebuild frontend:

```bash
cd /var/www/paymentexchange
php artisan config:cache

cd frontend
npm run build
cp -r .next/static .next/standalone/.next/static
sudo supervisorctl restart paymentexchange-frontend
```

---

## PART 7 — VERIFY EVERYTHING

```bash
# All system services
sudo systemctl status nginx php8.4-fpm postgresql redis supervisor

# All supervisor processes
sudo supervisorctl status
# paymentexchange-frontend    RUNNING
# paymentexchange-queue       RUNNING
# paymentexchange-scheduler   RUNNING

# Test endpoints
curl -I http://localhost:3000           # Next.js → 200
curl -I http://localhost:8000/api/v1    # Laravel direct → 404 JSON
curl -I http://<your-ip>/              # Frontend via Nginx → 200
curl -I http://<your-ip>/api/v1        # API via Nginx → 404 JSON

# Test login
curl -s http://<your-ip>/api/v1/auth/login -X POST \
  -H "Content-Type: application/json" \
  -d '{"login":"admin@example.com","password":"your_password"}'
```

---

## QUICK REFERENCE

### Daily commands

| Task | Command |
|---|---|
| Check all processes | `sudo supervisorctl status` |
| Restart queue | `sudo supervisorctl restart paymentexchange-queue` |
| Restart frontend | `sudo supervisorctl restart paymentexchange-frontend` |
| Restart all | `sudo supervisorctl restart all` |
| Check memory | `free -h` |
| Check disk | `df -h` |

### After code changes

```bash
cd /var/www/paymentexchange

# Pull latest code (if using git)
git pull

# Backend
composer install --optimize-autoloader --no-dev
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
sudo supervisorctl restart paymentexchange-queue

# Frontend (only if frontend changed)
cd frontend
npm install
npm run build
cp -r .next/static .next/standalone/.next/static
sudo supervisorctl restart paymentexchange-frontend
```

### Logs

```bash
# Laravel app log
tail -f /var/www/paymentexchange/storage/logs/laravel.log

# Queue worker log
tail -f /var/www/paymentexchange/storage/logs/queue-worker.log

# Frontend log
tail -f /var/www/paymentexchange/storage/logs/frontend.log

# Nginx error log
sudo tail -f /var/log/nginx/error.log

# Nginx access log
sudo tail -f /var/log/nginx/access.log
```

### Fix permissions (if file upload issues)

```bash
sudo chown -R www-data:www-data /var/www/paymentexchange/storage
sudo chmod -R 775 /var/www/paymentexchange/storage
sudo chown -R www-data:www-data /var/www/paymentexchange/bootstrap/cache
sudo chmod -R 775 /var/www/paymentexchange/bootstrap/cache
```

### Artisan shortcuts

```bash
cd /var/www/paymentexchange

php artisan tinker                          # interactive console
php artisan route:list --path=api           # list API routes
php artisan queue:failed                    # list failed jobs
php artisan queue:flush                     # clear failed jobs
php artisan cache:clear                     # clear all cache
php artisan config:clear                    # clear config cache
php artisan optimize:clear                  # clear everything
```

---

### For changenow image import
```bash
cd /var/www/paymentexchange
php artisan changenow:backfill-images
```
## SERVER INFO

| Item | Value |
|---|---|
| VM IP | 165.99.219.199 |
| App path | `/var/www/paymentexchange` |
| PHP version | 8.4 |
| Node version | 22 |
| Database | PostgreSQL 16 — `paymentexchange` |
| DB user | `dbuser` |
| Redis | `127.0.0.1:6379` |
| Laravel port (internal) | 8000 |
| Next.js port (internal) | 3000 |
| Public port | 80 (Nginx) |
| Admin email | `admin@example.com` |
