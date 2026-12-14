# Stage 1: PHP application builder
FROM php:8.4-fpm AS php-builder

# Install system dependencies
RUN apt-get update && apt-get install -y \
    build-essential \
    libpq-dev \
    libzip-dev \
    git \
    curl \
    && rm -rf /var/lib/apt/lists/*

# Install PHP extensions
RUN docker-php-ext-install \
    pdo_pgsql \
    zip \
    bcmath \
    pcntl \
    posix \
    sockets

# Install Redis extension
RUN pecl install redis \
    && docker-php-ext-enable redis

# Install Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Copy all application code first
COPY . .

# Create necessary Laravel directories
RUN mkdir -p bootstrap/cache storage/logs storage/framework/cache storage/framework/sessions storage/framework/views \
    && chown -R www-data:www-data bootstrap/cache storage \
    && chmod -R 755 bootstrap/cache storage

# Install dependencies (artisan file is now available)
RUN composer install --no-dev --optimize-autoloader --no-interaction

# Stage 2: Node.js builder for frontend assets
FROM node:22-alpine AS node-builder

WORKDIR /app/frontend

COPY frontend/package*.json ./

RUN npm install

COPY frontend/ .

# Lint runs separately (npm run lint); don't block the image build on it.
RUN npx next build --no-lint

# Stage 3: Production PHP image
FROM php:8.4-fpm

# Install system dependencies (split into build and runtime dependencies)
RUN apt-get update && apt-get install -y \
    # Build dependencies for extensions
    build-essential \
    libpq-dev \
    libzip-dev \
    # Runtime dependencies
    libpq5 \
    libzip5 \
    supervisor \
    nginx \
    curl \
    postgresql-client \
    netcat-openbsd \
    && rm -rf /var/lib/apt/lists/*

# Install PHP extensions
RUN docker-php-ext-install \
    pdo_pgsql \
    zip \
    bcmath \
    pcntl \
    posix \
    sockets

# Install Redis extension
RUN pecl install redis \
    && docker-php-ext-enable redis

# Clean up ONLY build dependencies, keep runtime ones
RUN apt-get update && apt-get purge -y \
    build-essential \
    libpq-dev \
    libzip-dev \
    && apt-get autoremove -y \
    && rm -rf /var/lib/apt/lists/*

# Configure PHP
COPY .docker/php/php.ini /usr/local/etc/php/conf.d/app.ini
COPY .docker/php/www.conf /usr/local/etc/php-fpm.d/www.conf

# Configure Nginx
COPY .docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY .docker/nginx/app.conf /etc/nginx/conf.d/app.conf

# Configure Supervisor
COPY .docker/supervisor/supervisord.conf /etc/supervisor/conf.d/supervisord.conf

WORKDIR /app

# Copy application from builder
COPY --from=php-builder /app /app

# Copy frontend assets from node builder
COPY --from=node-builder /app/frontend/.next /app/frontend/.next
COPY --from=node-builder /app/frontend/public /app/frontend/public

# Copy the entrypoint script
COPY ./scripts/docker-entrypoint.sh /docker-entrypoint.sh
RUN chmod +x /docker-entrypoint.sh

# Create necessary directories
RUN mkdir -p storage/logs storage/framework/cache storage/framework/sessions storage/framework/views \
    && chown -R www-data:www-data /app/storage /app/bootstrap/cache

# Set permissions
RUN chmod -R 755 storage bootstrap/cache

EXPOSE 8000 9000

ENTRYPOINT ["/docker-entrypoint.sh"]
