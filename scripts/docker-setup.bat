@echo off
setlocal enabledelayedexpansion

REM Docker Setup Script for Payment Exchange (Windows)
REM This script automates the initial Docker setup

echo.
echo 🐳 Payment Exchange Docker Setup
echo ==================================
echo.

REM Check if Docker is installed
docker --version >nul 2>&1
if errorlevel 1 (
    echo ❌ Docker is not installed. Please install Docker first.
    pause
    exit /b 1
)

docker-compose --version >nul 2>&1
if errorlevel 1 (
    echo ❌ Docker Compose is not installed. Please install Docker Compose first.
    pause
    exit /b 1
)

echo ✅ Docker and Docker Compose are installed
echo.

REM Copy environment file
if not exist .env (
    echo 📋 Creating .env file from .env.docker...
    copy .env.docker .env
    echo ✅ .env file created
) else (
    echo ℹ️  .env file already exists
)

echo.

REM Check if APP_KEY is set
for /f "tokens=2 delims==" %%i in ('type .env ^| findstr "^APP_KEY="') do set APP_KEY=%%i
if "!APP_KEY!"=="" (
    echo 🔑 Generating Laravel APP_KEY...
    docker-compose run --rm app php artisan key:generate
    echo ✅ APP_KEY generated
) else (
    echo ℹ️  APP_KEY already configured
)

echo.

REM Build images
echo 🏗️  Building Docker images...
docker-compose build --no-cache
if errorlevel 1 (
    echo ❌ Failed to build images
    pause
    exit /b 1
)
echo ✅ Images built successfully

echo.

REM Start services
echo 🚀 Starting services...
docker-compose up -d
if errorlevel 1 (
    echo ❌ Failed to start services
    pause
    exit /b 1
)
echo ✅ Services started

echo.

REM Wait for database to be ready
echo ⏳ Waiting for database to be ready...
for /l %%i in (1,1,30) do (
    docker-compose exec -T db pg_isready -U root >nul 2>&1
    if errorlevel 0 (
        echo ✅ Database is ready
        goto :db_ready
    )
    timeout /t 1 /nobreak >nul
)
echo ⚠️  Database may not be ready, proceeding anyway...

:db_ready
echo.

REM Run migrations
echo 📦 Running database migrations...
docker-compose exec app php artisan migrate --force
if errorlevel 1 (
    echo ⚠️  Migration completed with warnings
) else (
    echo ✅ Migrations completed
)

echo.

REM Set permissions
echo 🔐 Setting file permissions...
docker-compose exec app chown -R www-data:www-data /app/storage
docker-compose exec app chmod -R 755 /app/storage
echo ✅ Permissions set

echo.
echo 🎉 Setup complete!
echo.
echo 📍 Services are available at:
echo    - API/Backend: http://localhost:8000
echo    - Frontend: http://localhost:3000
echo    - Mail Testing: http://localhost:8025
echo.
echo 💡 Next steps:
echo    1. Review and update .env if needed
echo    2. Run: docker-compose logs -f
echo    3. Visit http://localhost:8000 in your browser
echo.
pause
