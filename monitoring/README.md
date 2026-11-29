# Monitoring and Logging

This directory adds local Prometheus, Grafana, Loki, Grafana Alloy, and AWS alarm definitions to the existing Drupal high-availability project. It does not alter or replace the Terraform, Ansible, Docker application, or CI/CD files.

## What was inspected

The existing local stack uses Docker Compose project `drupal-ha-local` and the default network `drupal-ha-local_default`.

| Component | Actual local service or endpoint |
|---|---|
| Drupal application | `drupal1`, `drupal2`; Apache/PHP on port 80 |
| Health check | `http://drupal1:80/healthz` and `http://drupal2:80/healthz`; HTTP 200 means OK, 503 means FAIL |
| Load balancer stand-in | `nginx` on port 80; `/nginx-health` returns plain text `ok` |
| Database | `db`, MariaDB 11.4, port 3306 |
| Cache | `redis`, Redis 7 |
| Shared storage stand-in | `drupal_files` and `drupal_private` Docker volumes |

The AWS stack defines EC2 instances in `drupal-ha-dev-app-asg`, an ALB target group and ALB, RDS MySQL 8.0 as `${project_name}-${environment}-mysql`, and EFS. Terraform currently uses `/` as the ALB health-check path in `terraform.tfvars`; the Ansible-managed application health path is `/healthz`. This configuration does not modify Terraform.

## Metrics

- **Prometheus** stores and evaluates metrics.
- **cAdvisor** supplies Docker container CPU, memory, and container lifecycle metrics.
- **blackbox_exporter** performs real HTTP checks against Drupal and Nginx health endpoints.
- **mysqld_exporter** exposes MariaDB metrics. It uses the local Drupal database credentials, so it may require the MariaDB user to have sufficient query privileges.
- **redis_exporter** exposes Redis availability and cache metrics.
- Nginx exposes no configured `/stub_status` endpoint, and Apache in the Docker image has no Prometheus exporter. Therefore no Nginx 5xx counter or Apache metric is claimed or alerted. AWS ALB metrics cover that gap in the AWS architecture.

## Logs

Grafana Alloy uses the read-only Docker socket to discover containers and collect container stdout/stderr. This is more practical than mounting individual log directories. It forwards logs to Loki. The Docker socket is mounted read-only, and neither Alloy nor Loki runs in privileged mode.

Docker socket access is powerful: even read-only, it lets a container inspect containers and logs. Only trusted local users should run this stack. Ensure the Codespace Docker socket is readable by the Alloy process; the socket mount is `/var/run/docker.sock:/var/run/docker.sock:ro`.

## Grafana

Provisioned datasources are Prometheus at port 9090 and Loki at port 3100. Provisioned dashboards cover:

- Drupal HTTP health and probe latency
- Container CPU and memory
- MariaDB availability, connections, queries, and threads
- Redis availability, clients, commands, and memory
- HTTP availability and latency
- Docker log volume and recent application/infrastructure logs

Grafana credentials default to `admin/admin` locally. Change `GRAFANA_ADMIN_USER` and `GRAFANA_ADMIN_PASSWORD` in the environment if needed; do not commit them.

## Prometheus alerts

- **ContainerUnavailable**: cAdvisor itself is not scraped.
- **DrupalHealthCheckFailing**: a configured HTTP health target has no successful probe.
- **HighContainerCPU**: a Compose service averages over 80% CPU for 5 minutes.
- **HighContainerMemory**: a container exceeds 512 MiB working memory for 5 minutes.
- **MariaDBUnavailable**: `mysql_up == 0`.
- **MariaDBHighConnections**: connected MariaDB threads exceed 80.
- **RedisUnavailable**: `redis_up == 0`.

The repository has no Nginx 5xx metric endpoint or 5xx counter, so no local Nginx 5xx rule is invented. AWS `HTTPCode_ELB_5XX_Count` is included in the CloudWatch definitions.

## AWS CloudWatch definitions

The file [cloudwatch-alarm-definitions.yml](aws/cloudwatch-alarm-definitions.yml) is a declaration only. It is not Terraform or an applied resource.

It includes:

- EC2 `CPUUtilization`, `StatusCheckFailed`, and system status checks.
- ALB `UnHealthyHostCount`, `HTTPCode_ELB_5XX_Count`, and `TargetResponseTime`.
- RDS `CPUUtilization`, `DatabaseConnections`, `FreeStorageSpace`, `ReadLatency`, and `WriteLatency`.
- EFS `BurstCreditBalance`, `PercentIOLimit`, `StorageBytes`, and `ClientConnections`.

Use Terraform outputs and AWS resource data to replace `<...>` dimensions. Activate alarms in a real deployment with Terraform `aws_cloudwatch_metric_alarm` resources or reviewed AWS CLI/CloudFormation changes. Add SNS topics and alarm actions explicitly. Do not enable alarms or create SNS resources merely to start this local demonstration.

## Start locally

From the repository root:

```bash
cd docker
cp .env.example .env
# Edit docker/.env for local-only passwords and settings.
docker compose --env-file .env.example up -d --build

cd ../monitoring
docker compose --project-name drupal-ha-local --env-file ../docker/.env.example -f docker-compose.monitoring.yml up -d
```

To use the edited `.env`, replace `--env-file ../docker/.env.example` with `--env-file ../docker/.env`.

Open:

- Grafana: `http://localhost:3000`
- Prometheus: `http://localhost:9090`
- Loki API: `http://localhost:3100`
- Alloy UI: `http://localhost:12345`

## Validation

Run static validation from the repository root:

```bash
docker compose --project-name drupal-ha-local \
  --env-file docker/.env.example \
  -f docker/docker-compose.yml \
  -f monitoring/docker-compose.monitoring.yml config --quiet

docker compose --project-name drupal-ha-local \
  --env-file docker/.env.example \
  -f docker/docker-compose.yml \
  -f monitoring/docker-compose.monitoring.yml ps
```

Check Docker Compose and JSON/YAML locally:

```bash
docker compose --project-name drupal-ha-local --env-file docker/.env.example \
  -f monitoring/docker-compose.monitoring.yml config --quiet
jq empty monitoring/grafana/provisioning/dashboards/*.json
```

Optional tools:

```bash
promtool check config monitoring/prometheus/prometheus.yml
promtool check rules monitoring/prometheus/rules/alerts.yml
alloy validate monitoring/alloy/config.alloy
```

Stop local monitoring:

```bash
cd monitoring
docker compose --project-name drupal-ha-local --env-file ../docker/.env.example \
  -f docker-compose.monitoring.yml down
```

Use `down -v` only if local monitoring Prometheus, Loki, and Grafana data may be deleted.

## What was and was not tested

The implementation files were created and tool availability was checked. Docker Compose, JSON/YAML parsing, and live container behavior may require Docker resources and container image pulls.

Validated in this session:
- Docker Compose CLI is installed.
- JSON files can be checked with `jq`.
- The existing Terraform, Ansible, Docker, and CI/CD files were inspected.

Not claimed as tested:
- `promtool` was not installed, so Prometheus configuration and rules were not executed.
- `alloy` was not installed, so Alloy configuration was not executed.
- Grafana provisioning and dashboards were not started in this session.
- Loki was not started.
- Exporter credentials and MariaDB privileges were not exercised against a running database.
- No Docker containers were started and no AWS resources or alarms were created.
