# Docker Production Deployment Guide

This document describes how to deploy the todo-me application using Docker in production environments.

## Overview

The application uses Docker Compose with two configuration files:

- `docker/docker-compose.yml` - Base configuration for development
- `docker/docker-compose.prod.yml` - Production overrides

## Security Features

### Development vs Production

| Feature | Development | Production |
|---------|-------------|------------|
| PostgreSQL port | Localhost only (127.0.0.1:5432) | Internal network only |
| Redis port | Localhost only (127.0.0.1:6379) | Internal network only |
| Redis authentication | Disabled | Required |
| OPcache validation | Enabled | Disabled |
| Resource limits | None | Configured |
| Health checks | Basic | Comprehensive |

### Port Binding

**Development:** Database and Redis ports are bound to localhost (127.0.0.1) to prevent external access while allowing local development tools.

**Production:** Ports are not exposed to the host at all. Services communicate only through the internal Docker network.

### Redis Authentication

In production, Redis requires a password. It is set in `docker/.env` and must also be in the app's Redis addresses (see below).

## First Deployment

### 1. Create the configuration files

Run as the user that will own and deploy the app, not root.

```bash
git clone https://github.com/Matt-PMCT/todo-me.git ~/todo-me && cd ~/todo-me
cp docker/.env.docker.example docker/.env.docker   # must exist; its values are overridden by docker/.env
```

`docker/.env` is read by Docker Compose:

```bash
POSTGRES_PASSWORD=<database-password>
REDIS_PASSWORD=<redis-password>
WEB_BIND=127.0.0.1    # only a reverse proxy on this machine can reach port 8083; 0.0.0.0 = whole network
```

`.env.local` is read by the app. Repeat the same passwords here. Letters and digits are safest, because other characters must be URL-encoded:

```bash
APP_ENV=prod
APP_SECRET=<output of: openssl rand -hex 32>
APP_URL=https://your-domain.com
DATABASE_URL="postgresql://todo_user:<database-password>@db:5432/todo_db?serverVersion=15&charset=utf8"
REDIS_URL="redis://:<redis-password>@redis:6379"
CORS_ALLOW_ORIGIN='^https://your-domain\.com$'
```

Add `REGISTRATION_ENABLED=1` if anyone should be able to create an account. It is off by default: only the first account on a new installation can register.

Then protect both files: `chmod 600 docker/.env .env.local`.

To store the app's passwords encrypted instead of in `.env.local`, see [Secrets vault](SECRETS.md). `docker/.env` stays as it is.

### 2. Deploy

```bash
./scripts/deploy/update-web.sh --no-backup
```

`--no-backup` is only for this first run, when there is no database to back up yet. The script builds and starts the containers, installs dependencies, runs migrations, compiles assets and warms the cache.

### 3. Check it

```bash
curl http://localhost:8083/api/v1/health
```

Then set up [HTTPS](SSL-SETUP.md) and [daily backups](#backups).

## Updating

Read [UPGRADING.md](../UPGRADING.md), then run:

```bash
./scripts/deploy/update-web.sh
```

Don't update by hand with only `git pull`: skipping the asset step breaks the web UI.

### If a deploy fails

The script stops at the first problem and ends with "Deploy did not finish", the version you had before and the newest backup. It says "Deployment complete!" only after `/api/v1/health` answers.

1. Read the error above that message.
2. Fix the cause and run the script again. It repeats every step, so nothing is skipped.

The database undoes a failed migration by itself (earlier ones from the same deploy stay), but the new code is already in place, so the site may show errors until the migration works. Restore a backup (see [Backups](#backups)) only if data was damaged: it also undoes everything entered since.

## Visitor addresses

Login and other limits are counted per IP address, so the app must see each visitor's real one. Your reverse proxy passes it in `X-Forwarded-For`, along with `X-Forwarded-Proto` (HTTPS) and `X-Forwarded-Prefix` (when the app runs under a path such as `/todo-me`). The app believes these headers only from the addresses in `SYMFONY_TRUSTED_PROXIES`.

- **Proxy on the same machine or network:** the default, `private_ranges`, works. Computers on that network could fake their address; to prevent that, list only `127.0.0.1` and the Docker network (`docker network inspect` shows it).
- **Cloudflare or another CDN in front:** add its published ranges in `.env.local`, or all its visitors share one limit. For Cloudflare, use every range from <https://www.cloudflare.com/ips/>:
  ```bash
  SYMFONY_TRUSTED_PROXIES=private_ranges,173.245.48.0/20,103.21.244.0/22,...
  ```

Never add `REMOTE_ADDR`: it trusts everyone, so any visitor could fake an address and avoid the limits.

## Resource Limits

Production configuration includes resource limits to prevent runaway containers:

| Service | CPU Limit | Memory Limit | Memory Reservation |
|---------|-----------|--------------|-------------------|
| PHP | 2 cores | 512MB | 256MB |
| Nginx | 1 core | 256MB | 128MB |
| PostgreSQL | 2 cores | 1GB | 512MB |
| Redis | 1 core | 512MB | 256MB |
| MCP | 1 core | 256MB | 128MB |

Adjust these values based on your server capacity and expected load.

## Health Checks

All services have health checks configured:

### PostgreSQL
- Command: `pg_isready`
- Interval: 10 seconds
- Retries: 5

### Redis
- Command: `redis-cli ping` (with auth in production)
- Interval: 10 seconds
- Retries: 5

### PHP-FPM
- Requires php-fpm-healthcheck script
- Interval: 30 seconds
- Start period: 30 seconds

### Nginx
- HTTP check on `/health` endpoint
- Interval: 30 seconds

### MCP Server
- HTTP check on `http://localhost:8000/health`
- Interval: 30 seconds
- Retries: 3
- No server-side API key: every caller sends their own Todo-Me API token

## Secrets Management

For enhanced security, consider using Docker secrets instead of environment variables:

```yaml
# docker-compose.prod.yml
secrets:
  db_password:
    file: ./secrets/db_password.txt
  redis_password:
    file: ./secrets/redis_password.txt

services:
  db:
    secrets:
      - db_password
    environment:
      POSTGRES_PASSWORD_FILE: /run/secrets/db_password
```

Create secret files:
```bash
mkdir -p docker/secrets
echo "your-db-password" > docker/secrets/db_password.txt
echo "your-redis-password" > docker/secrets/redis_password.txt
chmod 600 docker/secrets/*
```

## Troubleshooting

### Database Connection Issues

If the application can't connect to PostgreSQL:

1. Verify PostgreSQL is healthy:
   ```bash
   docker compose exec db pg_isready -U todo_user
   ```

2. Check environment variables:
   ```bash
   docker compose exec php printenv | grep DATABASE
   ```

### Redis Connection Issues

1. Verify Redis is healthy:
   ```bash
   docker compose exec redis redis-cli ping
   ```

2. In production, include password:
   ```bash
   docker compose exec redis redis-cli -a "${REDIS_PASSWORD}" ping
   ```

### Memory Issues

If containers are being killed (OOM):

1. Check current memory usage:
   ```bash
   docker stats
   ```

2. Increase limits in `docker-compose.prod.yml`

## Monitoring

Consider adding monitoring tools:

- **Prometheus/Grafana** for metrics
- **ELK Stack** for log aggregation
- **Sentry** for error tracking

Example Prometheus configuration:
```yaml
  prometheus:
    image: prom/prometheus:latest
    volumes:
      - ./prometheus.yml:/etc/prometheus/prometheus.yml
    networks:
      - todo-network
```

## Email and Reminders

Password resets, email verification and reminders need an outgoing mail account. Use an existing mailbox or a mail provider; running your own mail server isn't needed. In `.env.local`:

```bash
MAILER_DSN="smtps://user%40example.com:<password>@smtp.example.com:465"
MAIL_FROM_ADDRESS=user@example.com
MAIL_FROM_NAME="Todo-Me"
APP_URL=https://your-domain.com    # used for links in emails, including any path prefix
```

URL-encode special characters in the username and password (`@` is `%40`). The from address usually has to be the mailbox itself. For Gmail, use `smtp.gmail.com` and an app password. Apply the change and send a test:

```bash
docker compose -f docker/docker-compose.yml exec -T -u www php php bin/console cache:clear
docker compose -f docker/docker-compose.yml exec -T -u www php php bin/console mailer:test you@example.com
```

Reminders are sent by a job that must run every 10 minutes. Add it to the deploy user's crontab (`crontab -e`):

```
*/10 * * * * cd $HOME/todo-me && docker compose -f docker/docker-compose.yml exec -T -u www php php bin/console app:reminders:process >> $HOME/todo-me/var/log/reminders.log 2>&1
```

Each user gets one summary a day of tasks due today and overdue, at the time they choose in **Settings > Notifications** (7 AM by default), and an alert before tasks that have a due time. Failed emails are retried on the next run.

## Backups

`scripts/backup.sh` writes the PostgreSQL database to `backups/postgres_<timestamp>.sql.gz` and deletes backups older than 30 days. It runs before every deploy. To also run it daily, add this to the deploy user's crontab (`crontab -e`):

```
15 7 * * * $HOME/todo-me/scripts/backup.sh >> $HOME/todo-me/backups/backup.log 2>&1
```

Each run adds one line to `backups/backup.log`, starting `Backup OK` or `Backup FAILED` after the time.

Redis is not backed up. It only holds temporary data (sessions, undo tokens, caches), so the worst case is having to log in again.

### Restoring

```bash
./scripts/restore.sh                    # list backups
./scripts/restore.sh 20260124_120000    # restore one
```

The backup is loaded into a new database before anything is replaced, so a bad backup changes nothing. The previous database is kept as `todo_db_before_restore` until the next restore.

### Keeping a copy elsewhere

These backups are on the same server as the app, so they don't cover losing the server. When copying them off:

- Backups contain personal data and aren't encrypted. Encrypt them or store them somewhere private.
- Also keep a copy of the app's `APP_SECRET`, separately. Two-factor secrets are encrypted with it, so without it users with 2FA can't use their authenticator app after a restore on a new server. If you use the [secrets vault](SECRETS.md#keep-a-copy-of-the-key), keep a copy of its key too.

## SSL/TLS Configuration

For production, add SSL termination. Options include:

1. **Reverse Proxy (recommended):** Use nginx/traefik in front with SSL certificates
2. **Load Balancer:** AWS ALB, CloudFlare, etc.
3. **Direct SSL:** Configure nginx container with certificates

Example with Traefik:
```yaml
  traefik:
    image: traefik:v2.10
    command:
      - "--providers.docker=true"
      - "--entrypoints.websecure.address=:443"
      - "--certificatesresolvers.myresolver.acme.tlschallenge=true"
    ports:
      - "443:443"
    volumes:
      - /var/run/docker.sock:/var/run/docker.sock:ro
```

## Checklist

Before going live, verify:

- [ ] All environment variables set correctly
- [ ] Database password is strong
- [ ] Redis password is strong
- [ ] APP_SECRET is unique and random
- [ ] CORS_ALLOW_ORIGIN is properly configured
- [ ] Ports are not exposed to public network
- [ ] Health checks are passing
- [ ] Daily backups are scheduled
- [ ] SSL/TLS is enabled
- [ ] Monitoring is set up
- [ ] Log aggregation is configured
