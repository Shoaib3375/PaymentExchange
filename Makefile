.PHONY: help setup up down restart logs shell migrate seed test clean build lint

# Docker and services management
help:
	@echo "Payment Exchange Docker Commands"
	@echo "=================================="
	@echo "setup              - Initial Docker setup"
	@echo "up                 - Start all services"
	@echo "down               - Stop all services"
	@echo "restart            - Restart all services"
	@echo "logs               - View all logs"
	@echo "logs-app           - View app logs"
	@echo "logs-db            - View database logs"
	@echo "logs-frontend      - View frontend logs"
	@echo ""
	@echo "Laravel Commands"
	@echo "================"
	@echo "shell              - Open Laravel tinker shell"
	@echo "migrate            - Run database migrations"
	@echo "seed               - Seed the database"
	@echo "test               - Run tests"
	@echo "cache-clear        - Clear all caches"
	@echo ""
	@echo "Development"
	@echo "==========="
	@echo "build              - Build Docker images"
	@echo "clean              - Remove containers and volumes"
	@echo "lint               - Run code linting"

# Setup and initialization
setup:
	@./scripts/docker-setup.sh

setup-windows:
	@.\scripts\docker-setup.bat

# Container management
up:
	docker-compose up -d

down:
	docker-compose down

restart:
	docker-compose restart

build:
	docker-compose build

rebuild:
	docker-compose build --no-cache

logs:
	docker-compose logs -f

logs-app:
	docker-compose logs -f app

logs-db:
	docker-compose logs -f db

logs-frontend:
	docker-compose logs -f frontend

# Laravel commands
shell:
	docker-compose exec app php artisan tinker

migrate:
	docker-compose exec app php artisan migrate

migrate-fresh:
	docker-compose exec app php artisan migrate:fresh

seed:
	docker-compose exec app php artisan db:seed

test:
	docker-compose exec app php artisan test

test-coverage:
	docker-compose exec app php artisan test --coverage

cache-clear:
	docker-compose exec app php artisan cache:clear
	docker-compose exec app php artisan config:clear
	docker-compose exec app php artisan view:clear

# Database commands
db-access:
	docker-compose exec db psql -U root -d paymentexchange

db-backup:
	docker-compose exec db pg_dump -U root paymentexchange > backup_$(shell date +%Y%m%d_%H%M%S).sql
	@echo "Database backed up"

db-restore:
	docker-compose exec -T db psql -U root paymentexchange < backup.sql

# Cleaning
clean:
	docker-compose down -v --remove-orphans

clean-all:
	docker-compose down -v --remove-orphans
	docker system prune -f

# Development utilities
lint:
	docker-compose exec app ./vendor/bin/pint

format:
	docker-compose exec app ./vendor/bin/pint -r

# Quick access
app-bash:
	docker-compose exec app bash

db-bash:
	docker-compose exec db bash

frontend-bash:
	docker-compose exec frontend sh

# Health check
health:
	@echo "Checking service health..."
	@docker-compose ps
	@echo ""
	@echo "Database:"
	@docker-compose exec -T db pg_isready -U root || echo "Database not ready"
	@echo ""
	@echo "Redis:"
	@docker-compose exec -T redis redis-cli ping || echo "Redis not ready"
