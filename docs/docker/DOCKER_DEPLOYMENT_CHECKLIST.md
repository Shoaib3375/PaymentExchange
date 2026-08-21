# Docker Deployment Checklist

Use this checklist when deploying to staging, production, or any environment.

## Pre-Deployment

### Code Preparation
- [ ] All code is committed to repository
- [ ] No uncommitted changes (`git status`)
- [ ] Latest code is pulled from main branch
- [ ] All migrations are created and committed
- [ ] Database seeders are up to date
- [ ] Environment variables are documented in `.env.example`

### Testing
- [ ] All tests pass locally: `make test`
- [ ] Linting passes: `make lint`
- [ ] Frontend builds successfully: `docker-compose exec frontend npm run build`
- [ ] No security vulnerabilities: `docker-compose exec app composer audit`

### Documentation
- [ ] README is up to date
- [ ] CHANGELOG is updated
- [ ] Migration instructions are documented
- [ ] Configuration changes are documented

## Development Environment Validation

### Docker Environment
- [ ] Docker version is 20.10+
- [ ] Docker Compose version is 1.29+
- [ ] Project builds without errors: `docker-compose build --no-cache`
- [ ] All containers start successfully: `docker-compose up -d`

### Services Health Check
```bash
make health
```
- [ ] app container is running
- [ ] db (PostgreSQL) is running and healthy
- [ ] redis is running and healthy
- [ ] All containers show "Up" status

### Application Health
- [ ] Backend API responds: `curl http://localhost:8000/health`
- [ ] Database migrations completed successfully
- [ ] Frontend loads: `curl http://localhost:3000`
- [ ] No error logs: `docker-compose logs --tail=20`

## Staging Deployment

### Pre-Deployment Setup
- [ ] Staging server has Docker installed
- [ ] Staging server has Docker Compose installed
- [ ] Sufficient disk space (20GB+ recommended)
- [ ] Sufficient RAM (8GB+ recommended)
- [ ] Network access is configured (ports 443, 80, 3000)

### Environment Configuration
- [ ] `.env` file created for staging with:
  - [ ] `APP_ENV=staging`
  - [ ] `APP_DEBUG=false` (or minimal logging)
  - [ ] `APP_URL` set to staging domain
  - [ ] Database credentials for staging DB
  - [ ] Strong passwords set
  - [ ] Mail configuration for staging
  - [ ] Redis password set
  - [ ] Storage configuration for uploads

### Database Setup
- [ ] Create empty PostgreSQL database on staging server
- [ ] Or ensure RDS/managed database is configured
- [ ] Database user created with appropriate permissions
- [ ] Backup strategy is in place

### Deployment
```bash
# Clone repository to staging
git clone <repo-url> payment-exchange-staging
cd payment-exchange-staging

# Set up environment
cp .env.docker .env
# Edit .env for staging values

# Build and deploy
docker-compose build
docker-compose up -d

# Run migrations
docker-compose exec app php artisan migrate --force

# Seed data if needed
docker-compose exec app php artisan db:seed
```

### Post-Deployment Validation
- [ ] All containers are running: `docker-compose ps`
- [ ] API responds correctly
- [ ] Frontend loads without errors
- [ ] Database queries work
- [ ] Email sending works (check Mailpit)
- [ ] File uploads work
- [ ] Queue jobs process correctly
- [ ] Scheduler runs tasks

### SSL/HTTPS Setup
- [ ] SSL certificate obtained (Let's Encrypt)
- [ ] Certificate placed in `.docker/certs/`
- [ ] Nginx config updated for HTTPS
- [ ] HTTP redirects to HTTPS
- [ ] SSL certificate auto-renewal configured

### Monitoring
- [ ] Application monitoring enabled
- [ ] Error tracking configured (e.g., Sentry)
- [ ] Log aggregation configured
- [ ] Alerts set up for critical errors

## Production Deployment

### Pre-Production Checklist
- [ ] Thoroughly tested on staging
- [ ] All stakeholders approve deployment
- [ ] Rollback plan documented
- [ ] Database backup created
- [ ] Production database exists and is accessible
- [ ] All secrets are stored securely (not in .env file)
- [ ] Rate limiting configured
- [ ] Security headers configured

### Production Environment Setup
- [ ] Production server(s) provisioned
- [ ] Docker and Docker Compose installed
- [ ] Sufficient resources allocated:
  - [ ] CPU: 4+ cores
  - [ ] RAM: 16GB+
  - [ ] Storage: 100GB+ SSD
- [ ] Backups automated
- [ ] Monitoring configured

### Secrets Management
- [ ] Use Docker secrets or environment management
- [ ] Don't commit secrets to repository
- [ ] Store in secure vault (AWS Secrets Manager, HashiCorp Vault, etc.)
- [ ] Rotate secrets regularly
- [ ] API keys are unique to environment

### Production .env Configuration
```env
APP_NAME=PaymentExchange
APP_ENV=production
APP_KEY=base64:xxxxx (GENERATE NEW KEY)
APP_DEBUG=false
APP_URL=https://yourdomain.com

# Database with strong password
DB_CONNECTION=pgsql
DB_HOST=your-prod-db-host
DB_PORT=5432
DB_DATABASE=paymentexchange_prod
DB_USERNAME=prod_user
DB_PASSWORD=VERY_STRONG_PASSWORD

# Redis with password
REDIS_HOST=your-prod-redis-host
REDIS_PASSWORD=STRONG_PASSWORD

# Production mail
MAIL_MAILER=smtp
MAIL_HOST=your-smtp-host
MAIL_PORT=587
MAIL_USERNAME=your-email
MAIL_PASSWORD=your-password
MAIL_FROM_ADDRESS=noreply@yourdomain.com

# Storage
FILESYSTEM_DISK=s3  # or local
AWS_ACCESS_KEY_ID=xxx
AWS_SECRET_ACCESS_KEY=xxx
AWS_DEFAULT_REGION=us-east-1
AWS_BUCKET=your-bucket
```

### Deployment Steps
```bash
# On production server
cd /app

# Update code
git pull origin main

# Set environment
# Copy production .env (from secure location)
cp /secure/location/.env .

# Generate new app key (if first time)
docker-compose run --rm app php artisan key:generate

# Build images
docker-compose -f docker-compose.yml -f docker-compose.prod.yml build

# Start services
docker-compose -f docker-compose.yml -f docker-compose.prod.yml up -d

# Run migrations
docker-compose exec app php artisan migrate --force

# Optimize for production
docker-compose exec app php artisan config:cache
docker-compose exec app php artisan route:cache
docker-compose exec app php artisan view:cache

# Verify deployment
docker-compose exec app php artisan health
```

### Post-Deployment Production Checks
- [ ] All containers running: `docker-compose ps`
- [ ] API responds with SSL: `curl -I https://yourdomain.com`
- [ ] Homepage loads correctly
- [ ] Key user flows tested
- [ ] Payment processing works (if applicable)
- [ ] Webhooks are receivable
- [ ] Email notifications sending
- [ ] Logging working correctly
- [ ] Performance acceptable (no timeouts)
- [ ] Database queries performant

### Monitoring & Alerts
- [ ] Error tracking active (e.g., Sentry)
- [ ] Application metrics being collected
- [ ] Health check endpoint configured
- [ ] Uptime monitoring enabled
- [ ] Critical alerts configured
- [ ] On-call rotation set up

## Maintenance

### Regular Tasks
- [ ] Database backups verified daily
- [ ] Log rotation configured
- [ ] Unused volumes cleaned up
- [ ] Docker images pruned regularly
- [ ] Security updates applied
- [ ] Dependencies updated monthly

### Health Checks
```bash
# Weekly health check
docker-compose exec app php artisan health
docker-compose exec db pg_isready -U root
docker-compose exec redis redis-cli ping

# Check logs for errors
docker-compose logs --tail=100 | grep -i error
```

### Backup Strategy
- [ ] Daily automated database backups
- [ ] Backups stored off-site
- [ ] Backup restore tested monthly
- [ ] Retention policy: 30 days
- [ ] Recovery time objective (RTO) < 1 hour
- [ ] Recovery point objective (RPO) < 1 hour

### Updates
- [ ] Monthly security patches
- [ ] Laravel framework updates
- [ ] PHP version updates (plan well)
- [ ] Database version updates
- [ ] Node.js version updates
- [ ] Dependency updates with testing

## Rollback Plan

If deployment fails:

```bash
# Stop new version
docker-compose down

# Restore previous image
docker pull registry.com/payment-exchange:previous-tag

# Update docker-compose.yml image reference

# Restore database backup
docker-compose exec -T db psql -U root paymentexchange < backup.sql

# Restart with previous version
docker-compose up -d

# Verify
docker-compose logs
```

**Estimated rollback time: 15-30 minutes**

## Post-Deployment Monitoring (24-48 hours)

After deployment, monitor closely for:

- [ ] Error rates normal (< 0.1%)
- [ ] Response times acceptable
- [ ] Database performance normal
- [ ] No memory leaks
- [ ] Queue processing normal
- [ ] No unexpected exceptions
- [ ] User reports any issues?

## Communication

- [ ] Notify stakeholders of deployment
- [ ] Document deployment in change log
- [ ] Update status page if applicable
- [ ] Communicate any downtime
- [ ] Follow up with team on success

## Final Sign-Off

- [ ] Product Lead: _________________ Date: _______
- [ ] DevOps/Tech Lead: _________________ Date: _______
- [ ] QA Lead: _________________ Date: _______

---

## Useful Commands Reference

```bash
# Health check
docker-compose exec app php artisan health

# Clear caches (after deployment)
docker-compose exec app php artisan cache:clear
docker-compose exec app php artisan config:cache
docker-compose exec app php artisan route:cache

# View logs
docker-compose logs -f

# Database backup
docker-compose exec db pg_dump -U root paymentexchange > backup_$(date +%Y%m%d_%H%M%S).sql

# Restart all services
docker-compose restart

# Update and restart
docker-compose pull && docker-compose up -d
```

---

**Remember: A successful deployment is one where users don't notice anything happened!** 🚀
