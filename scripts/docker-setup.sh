#!/bin/bash

# Docker Setup Script for Payment Exchange
# This script automates the initial Docker setup

set -e

echo "🐳 Payment Exchange Docker Setup"
echo "=================================="

# Check if Docker is installed
if ! command -v docker &> /dev/null; then
    echo "❌ Docker is not installed. Please install Docker first."
    exit 1
fi

if ! command -v docker-compose &> /dev/null; then
    echo "❌ Docker Compose is not installed. Please install Docker Compose first."
    exit 1
fi

echo "✅ Docker and Docker Compose are installed"
echo ""

# Copy environment file
if [ ! -f .env ]; then
    echo "📋 Creating .env file from .env.docker..."
    cp .env.docker .env
    echo "✅ .env file created"
else
    echo "ℹ️  .env file already exists"
fi

echo ""

# Check if .env has APP_KEY
if grep -q "APP_KEY=$" .env; then
    echo "🔑 Generating Laravel APP_KEY..."
    docker-compose run --rm app php artisan key:generate
    echo "✅ APP_KEY generated"
else
    echo "ℹ️  APP_KEY already configured"
fi

echo ""

# Build images
echo "🏗️  Building Docker images..."
docker-compose build --no-cache
echo "✅ Images built successfully"

echo ""

# Start services
echo "🚀 Starting services..."
docker-compose up -d
echo "✅ Services started"

echo ""

# Wait for database to be ready
echo "⏳ Waiting for database to be ready..."
until docker-compose exec -T db pg_isready -U root > /dev/null 2>&1; do
    sleep 1
done
echo "✅ Database is ready"

echo ""

# Run migrations
echo "📦 Running database migrations..."
docker-compose exec app php artisan migrate --force
echo "✅ Migrations completed"

echo ""

# Set permissions
echo "🔐 Setting file permissions..."
docker-compose exec app chown -R www-data:www-data /app/storage
docker-compose exec app chmod -R 755 /app/storage
echo "✅ Permissions set"

echo ""
echo "🎉 Setup complete!"
echo ""
echo "📍 Services are available at:"
echo "   - API/Backend: http://localhost:8000"
echo "   - Frontend: http://localhost:3000"
echo "   - Mail Testing: http://localhost:8025"
echo ""
echo "💡 Next steps:"
echo "   1. Review and update .env if needed"
echo "   2. Run: docker-compose logs -f"
echo "   3. Visit http://localhost:8000 in your browser"
echo ""
