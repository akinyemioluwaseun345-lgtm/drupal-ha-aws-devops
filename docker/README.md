# Docker: local development and demonstration environment

> **This is a LOCAL environment on one machine.** It imitates the *shape* of the AWS design from the
> Terraform project so it can be run and demonstrated without an AWS account. It is **not** an AWS
> deployment, **not** Multi-AZ, **not** Amazon RDS and **not** Amazon EFS.

## Architecture

```
 browser / curl
      |  http://localhost:8080  (bound to 127.0.0.1 only)
      v
 +-----------+      round-robin       +---------+     +-----------+
 |   nginx   | ---------------------> | drupal1 | --> |    db     |  MariaDB
 | (load     |                        +---------+     | (MariaDB) |
 |  balancer)| ---------------------> | drupal2 | --> +-----------+
 +-----------+                        +---------+
                                       |  |   \
                                       |  |    +--> redis  (cache)
                                       v  v
                              drupal_files + drupal_private  (shared Docker volumes)

 drupal-init: one-shot job that installs Drupal once, enables Redis, then exits.
```

| Local piece | What it stands in for in the AWS design | Important difference |
|---|---|---|
| `nginx` | Application Load Balancer | Plain nginx on one host; no multi-AZ, no AWS health-check integration |
| `drupal1`, `drupal2` | The Auto Scaling Group's two Drupal servers | Two fixed containers, no auto scaling; same image |
| `db` (MariaDB 11.4) | Amazon RDS MySQL (Multi-AZ) | One container, **no standby and no failover**; MariaDB, not MySQL 8.0 |
| `drupal_files` volume | Amazon EFS | A local Docker volume on one host, not a network file system |
| `redis` | (not in the Terraform design) | Added for the Drupal cache; cache-only, not persistent |
| `.env` file | AWS Secrets Manager | Plain local file; never commit it |

## Files in this directory

| File | Purpose |
|---|---|
| `Dockerfile` | Builds the single Drupal image: PHP 8.3 + Apache, Drupal 11.4.14 (recommended-project), Drush, Redis module, PHP extensions |
| `docker-compose.yml` | Defines all services, volumes, health checks and start order |
| `.env.example` | Template for local settings; copy to `.env` |
| `.gitignore` | Keeps `.env` out of Git |
| `.dockerignore` | Keeps `.env` and unneeded files out of the image build |
| `apache/000-default.conf` | Virtual host: docroot `/var/www/drupal/web`, blocks `install.php` |
| `apache/drupal-local.conf` | Global Apache settings, the `/healthz` alias, the `X-Served-By` header |
| `php/90-drupal.ini` | PHP settings (same values as the Ansible `php` role) |
| `drupal/settings.php` | Drupal settings; reads the database, Redis and hash salt from environment variables |
| `drupal/healthz.php` | The `/healthz` endpoint |
| `nginx/default.conf` | Load-balancer configuration |
| `scripts/drupal-init.sh` | One-shot installer (Drush) used by the `drupal-init` service |
| `scripts/db-has-drupal.php` | Safety check: is there already a Drupal site in the database? |

## Consistency with the Ansible project

* Same paths: code in `/var/www/drupal`, document root `/var/www/drupal/web`, health script in `/var/www/health`.
* Same `/healthz` contract: HTTP 200 `OK` or HTTP 503 `FAIL: <checks>`. It does not bootstrap Drupal and does
  not query the database. The checks are named for this environment (`shared_files`, `drupal_code`,
  `db_config`) instead of `efs_mounted` and `db_credentials`.
* Same PHP limits (256M memory, 32M uploads), same Drupal version (11.4.14, also set in `ansible/roles/drupal/defaults/main.yml`),
  same Drush major version (`^13`), and `install.php` is blocked on the web in both.
* Differences on purpose: Apache runs PHP as a module here (Docker convention) instead of PHP-FPM;
  secrets come from `.env` instead of Secrets Manager; the shared storage is a Docker volume.

## How Drupal gets its database settings

`drupal/settings.php` is copied into the image and builds Drupal's `$databases` array from the
environment variables `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` and `DB_PASSWORD`. Compose passes
those variables (read from `.env`) to `drupal-init`, `drupal1` and `drupal2`; the host is the service
name `db`, which Docker's internal DNS resolves. If a required variable is missing, `settings.php`
stops with a clear error instead of connecting with empty values. The database is not published to the host.

## How the load balancer works

Nginx has two upstream servers, `drupal1:80` and `drupal2:80`, and uses its default round-robin
method, so requests alternate. If one container errors or times out, nginx retries the request on the other one,
and after three failures it skips that container for ten seconds. Responses carry `X-Served-By: drupal1`
or `drupal2` (and `X-Upstream-Addr`) so you can see who answered. Nginx forwards `Host` and
`X-Forwarded-*` headers; Drupal trusts them only from the address that connects to it, and the web
containers are not reachable from outside the Docker network.

## How shared storage works

Both web containers mount the same named volume at `/var/www/drupal/web/sites/default/files`, so a file
written by one is immediately visible to the other. A second volume (`drupal_private`) holds private
files and the configuration sync directory. The hash salt is the same in both containers because both
receive the same `DRUPAL_HASH_SALT`, and sessions live in the shared database, so a login survives
being sent to the other container. Drupal's code lives in the image, not in a volume.

## Start-up order

`db` and `redis` become healthy, then `drupal-init` runs (installs Drupal only if the database has no
Drupal tables, then enables the Redis module), then `drupal1` and `drupal2` start and pass their
`/healthz` check, and finally `nginx` starts. Installing from a single one-shot job avoids two containers
racing to install into the same database.

## Setup

Run these from this `docker/` directory.

```
cp .env.example .env
```

Edit `.env`: replace every `change-me` value with your own local-only values, and generate the salt:

```
sed -i "s/^DRUPAL_HASH_SALT=.*/DRUPAL_HASH_SALT=$(openssl rand -hex 32)/" .env
```

Check the configuration, build and start:

```
docker compose config --quiet        # validates the file and that required variables are set
docker compose up -d --build         # the first build takes several minutes
docker compose ps
docker compose logs drupal-init      # shows the Drupal installation
```

Then open `http://localhost:8080/` (in GitHub Codespaces, open the forwarded port 8080).
Log in with the `DRUPAL_ADMIN_USER` and `DRUPAL_ADMIN_PASSWORD` from your `.env`.

## Testing plan

1. **Health and routing**
   ```
   curl -i http://localhost:8080/healthz                       # 200 and "OK"
   curl -sI http://localhost:8080/ | head -1                   # 200
   curl -sI http://localhost:8080/core/install.php | head -1   # 403 (blocked on purpose)
   ```
2. **Load balancing** (the answering container should alternate)
   ```
   for i in $(seq 1 10); do curl -sI http://localhost:8080/healthz | grep -i x-served-by; done
   ```
3. **Database connection from both containers**
   ```
   docker compose exec -u www-data -e HOME=/tmp drupal1 vendor/bin/drush status --fields=db-status,bootstrap
   docker compose exec -u www-data -e HOME=/tmp drupal2 vendor/bin/drush status --fields=db-status,bootstrap
   ```
   Expect `Connected` and `Successful` for both.
4. **Shared files**
   ```
   docker compose exec -u www-data drupal1 sh -c 'echo shared > /var/www/drupal/web/sites/default/files/shared-test.txt'
   docker compose exec drupal2 cat /var/www/drupal/web/sites/default/files/shared-test.txt
   for i in 1 2 3 4; do curl -s http://localhost:8080/sites/default/files/shared-test.txt; done
   ```
   Every request should return `shared`, whichever container answers. Remove the test file afterwards.
5. **Sessions and salt:** log in in the browser and reload several times; you should stay logged in
   while requests alternate between the containers.
6. **Redis:** browse a few pages, then run `docker compose exec redis redis-cli dbsize` (the count should
   be above zero), and open `/admin/reports/redis` as the admin user.
7. **One container down:**
   ```
   docker compose stop drupal1
   for i in 1 2 3 4; do curl -sI http://localhost:8080/healthz | grep -iE "^HTTP|x-served-by"; done
   docker compose start drupal1
   ```
   All answers should now come from `drupal2`.
8. **Persistence:** `docker compose down` followed by `docker compose up -d` keeps your site. Note that
   `docker compose down -v` **deletes the database and uploaded files**.

## Not tested yet

These files were only checked statically (YAML structure, variable references, shell syntax). Docker was not
available when they were written, so nothing here has been built or started. Please treat the first `docker compose up --build` as the first real test, and
note these assumptions in particular:

* `drush site:install` using the database already defined in `settings.php`, without `--db-url`.
* The Redis module integration (`redis.services.yml` plus enabling the module) with Drupal 11.4.14 and
  whatever `drupal/redis` version Composer selects.
* The PHP extension and library package names on the current `php:8.3-apache` base image.
* The MariaDB health-check command and the `X-Served-By` header (Apache `PassEnv`).

## Limitations

* One host only: no AZ failure can be demonstrated, and the database has no standby.
* Core Drupal is pinned to an exact version, but Composer resolves the other dependencies
  (Drush, `drupal/redis`) and the `redis` PHP extension at build time, so two builds on different days can differ.
  Commit a `composer.lock` later if you need exact repeatability.
* HTTP only, no TLS. Development credentials in `.env` are not a model for secret handling in AWS.
* `drupal1` and `drupal2` are two explicit services; adding a third means copying a service block and
  adding it to `nginx/default.conf`.
* MariaDB is used for convenience; the AWS design uses MySQL 8.0, so behaviour can differ slightly.

## Troubleshooting

* `required variable ... is missing`: you have not created or filled `.env`.
* `drupal-init` fails: `docker compose logs drupal-init`. Fix the cause, then `docker compose up -d` again.
* Port already in use: change `HTTP_PORT` in `.env`.
* Start completely fresh (destroys local data): `docker compose down -v`.
