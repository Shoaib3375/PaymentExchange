# PaymentExchange — Ansible Deployment

Automates full server setup and app deployment on a fresh Ubuntu EC2 instance.

## Structure

```
ansible/
├── ansible.cfg                  # Ansible configuration
├── inventory.ini                # Target server(s)
├── site.yml                     # Full setup playbook (run once)
├── deploy.yml                   # Code update playbook (run on each deploy)
├── group_vars/
│   └── all.yml                  # All variables (passwords, paths, versions)
└── roles/
    ├── common/                  # System packages, UFW firewall
    ├── php/                     # PHP 8.4, extensions, FPM config
    ├── postgresql/              # PostgreSQL 16, DB, user
    ├── redis/                   # Redis with password + memory limits
    ├── nodejs/                  # Node.js 22
    ├── nginx/                   # Nginx routing Laravel + Next.js
    ├── app/                     # Laravel deploy, migrate, seed, cache
    ├── frontend/                # Next.js build + standalone copy
    └── supervisor/              # Queue worker, scheduler, frontend process
```

---

## Prerequisites

Install Ansible on your local machine:

```bash
# macOS
brew install ansible

# Ubuntu/Debian
sudo apt install ansible

# Windows (WSL recommended)
sudo apt install ansible
```

---

## Setup

### 1. Update inventory

Edit `inventory.ini` and set your EC2 IP and SSH key path:

```ini
[paymentexchange]
server ansible_host=<your-ec2-ip> ansible_user=ubuntu ansible_ssh_private_key_file=~/.ssh/your-key.pem
```

### 2. Update variables

Edit `group_vars/all.yml` and fill in your actual values:

```yaml
app_repo: "https://github.com/youruser/PaymentExchange.git"
db_password: "your_strong_db_password"
redis_password: "your_redis_password"
app_url: "http://<your-ec2-ip>"
```

---

## Usage

### First-time full setup (fresh EC2 instance)

```bash
cd ansible
ansible-playbook site.yml
```

This will:
- Install PHP 8.4, PostgreSQL 16, Redis, Node.js 22, Nginx, Supervisor
- Clone the repo and configure `.env`
- Run `composer install`, `migrate`, `db:seed`
- Build Next.js frontend
- Configure all Supervisor processes
- Set up Nginx routing

Takes ~10-15 minutes on a fresh instance.

### Deploy code updates

```bash
cd ansible
ansible-playbook deploy.yml
```

This will:
- Pull latest code from Git
- Run `composer install` and `migrate`
- Rebuild Next.js frontend
- Restart queue worker and frontend process
- Reload Nginx

### Run with verbose output

```bash
ansible-playbook site.yml -v       # verbose
ansible-playbook site.yml -vvv     # very verbose (debug)
```

### Dry run (check what would change)

```bash
ansible-playbook site.yml --check
```

### Run a specific role only

```bash
ansible-playbook site.yml --tags nginx
ansible-playbook site.yml --tags app,frontend
```

---

## After deployment

- Frontend: `http://<your-ec2-ip>/`
- API: `http://<your-ec2-ip>/api/v1`
- Admin login: `admin@example.com` / `password123`

**Change the admin password immediately after first deploy.**

---

## Troubleshooting

| Issue | Fix |
|---|---|
| SSH permission denied | Check key path in `inventory.ini` |
| Composer not found | Re-run `php` role: `--tags php` |
| DB connection failed | Check `db_password` in `group_vars/all.yml` |
| Frontend blank | Rebuild: `ansible-playbook deploy.yml` |
| Supervisor not starting | SSH in and run `sudo supervisorctl status` |
