# GitHub Actions: continuous integration

`ci.yml` checks the Terraform, Ansible, Docker and (when present) Kubernetes files automatically.

> **This is automated validation, not deployment.** The workflow never provisions AWS resources, never
> runs `terraform apply` or `terraform destroy`, never connects to a server, and uses no secrets or AWS
> credentials. A green run means the files are well-formed and consistent. It does **not** mean the
> application has been deployed or is running anywhere.

## When it runs

* on every push to `main`
* on every pull request targeting `main`
* manually: **Actions** tab, **CI**, **Run workflow**

A newer push to the same pull request cancels the older run. Jobs get read-only repository access
(`permissions: contents: read`) and have timeouts.

## Jobs

| Job | What it does | Needs |
|---|---|---|
| `terraform` | `terraform fmt -check -recursive`, `terraform init -backend=false`, `terraform validate` (no AWS access) | none |
| `ansible` | installs Ansible and linters, installs the collections from `requirements.yml`, syntax-checks the playbooks, checks the example inventory, runs yamllint and ansible-lint, renders every template with dummy values, lints the rendered PHP | none |
| `docker` | validates `docker-compose.yml` with `.env.example`, checks the Drupal version matches Ansible, builds the Drupal image, runs static tests inside it, tests the Nginx config | `terraform`, `ansible` |
| `kubernetes` | validates manifests in `k8s/` with kubeconform **only if** it finds some; otherwise prints a notice and passes | none |
| `ci-result` | single pass/fail summary of the four jobs (use it as the required check in branch protection) | all |

The `docker` job waits for the two cheap jobs so a typo does not cost a multi-minute image build.

## Tests performed

**Terraform:** formatting; `init` without a backend; `validate`.

**Ansible:** syntax check of `site.yml`, `check_connectivity.yml`, `verify.yml` and `tests/render_templates.yml`;
the example inventory parses; yamllint (`ansible/.yamllint`); ansible-lint (`ansible/.ansible-lint`);
all seven templates render with dummy values and none is empty; `php -l` on the rendered `settings.php`
and `healthz.php`. The rendered files are uploaded as an artifact (kept 7 days).

**Docker:**
* `docker compose --env-file .env.example config` succeeds (all required variables resolve)
* Drupal version in `docker/.env.example` equals the one in `ansible/roles/drupal/defaults/main.yml`
* the image builds
* inside the built image (short `docker run --rm` commands; no service is started and nothing is published):
  PHP is 8.3; the extensions Drupal needs are loaded; Drupal core is the expected version; Drush and the Redis
  module are present; the Apache document root is `/var/www/drupal/web`; PHP syntax of the project's PHP files;
  `apache2ctl -t`; `/healthz` returns `OK` with database variables and `FAIL: db_config` without them;
  `settings.php` takes the database settings and hash salt from environment variables and refuses to load
  when they are missing
* no credential-like variables are baked into the image
* `nginx -t` accepts `docker/nginx/default.conf`

**Kubernetes:** if `k8s/` contains plain manifests (files with `apiVersion` and `kind` and no Helm `{{` templates),
they are validated with kubeconform against the official schemas. Helm charts and Kustomize overlays are
not rendered yet.

**Not tested:** that the containers actually start and serve pages together, that Drupal installs, and anything
in AWS. The compose stack is started by hand (see `docker/README.md`).

## Enabling and running it on GitHub

1. Put the file at `.github/workflows/ci.yml` at the **repository root** (same level as `terraform/`, `ansible/`, `docker/`), then commit and push to `main`.
2. Open the repository's **Actions** tab. If Actions is disabled, enable it under **Settings, Actions, General**.
3. Push a commit or open a pull request to `main`; the workflow starts by itself. To run it manually, choose **CI** in the left list, then **Run workflow**.
4. Click a run to see each job's log. Failed steps are marked in red; the **Artifacts** section holds the rendered templates.
5. Optional: in **Settings, Branches, Add branch protection rule** for `main`, require the **CI result** check before merging. The check name appears only after the workflow has run once.

Nothing needs to be configured: there are no secrets or variables. If you work in a Codespace, push your branch as usual; the workflow runs on GitHub, not in the Codespace.

## Cost

Standard GitHub-hosted runners are free without limit for public repositories. Private repositories get a monthly allowance of free minutes that depends on your plan. A run should take roughly 10 to 20 minutes in total, most of it the Docker image build; check your plan's limit if the repository is private.

## What a real deployment would need (not implemented)

There is deliberately no deploy job: no staging or production environment exists, and a job that only pretended
to deploy would be misleading. To add genuine staging, smoke tests and approval-gated production later you would need:

1. **AWS accounts and region.** Ideally a separate account (or at least separate state and names) for staging and production, with the budget and cost alerts agreed first.
2. **Remote Terraform state.** The configuration currently has no backend. Add an S3 bucket (plus locking) per environment and a `-backend-config` for each.
3. **Keyless AWS access from GitHub.** An IAM OIDC identity provider for `token.actions.githubusercontent.com` and one IAM role per environment, trusted only for this repository and environment. The workflow then needs `permissions: id-token: write` and an AWS credentials action. No long-lived access keys should be stored in GitHub.
4. **GitHub Environments** named `staging` and `production`. Production gets *required reviewers*, which is the approval step. Per-environment settings would hold the role ARN, region and state bucket; none of these are passwords. Protection rules on environments in private repositories may require a paid GitHub plan, so check yours.
5. **Terraform steps.** `terraform plan` on pull requests; `terraform apply` for staging after merge, inside the `staging` environment; `terraform apply` for production only after approval, using the same commit.
6. **Ansible against the new servers.** The runner needs the AWS CLI Session Manager plugin and a private S3 bucket for file transfer (`ANSIBLE_AWS_SSM_BUCKET_NAME`). The Terraform outputs the playbooks need are `efs_file_system_id`, `db_secret_arn` and `alb_dns_name`. The inventory filter is fixed to `Environment: dev`, so it must become per-environment, and `group_vars/all/main.yml` values must match each environment.
7. **Smoke tests after staging.** For example `curl` of `http://<alb_dns_name>/healthz` and `/` expecting HTTP 200, plus the existing `verify.yml`. Then switch `asg_health_check_type` to `ELB` once they pass.
8. **Production safety.** A manual approval, a documented rollback (previous Terraform commit and Ansible run), and the real domain and HTTPS certificate if wanted (the current Terraform only has an HTTP listener).
9. **Running costs.** Staging and production on the Multi-AZ design (NAT Gateways, ALB, RDS Multi-AZ, EC2, EFS) cost money while they exist. Decide whether staging is permanent or created and removed per test, and never automate `destroy` without an explicit approval step.

## Keeping the actions current

The workflow uses the official actions `actions/checkout`, `actions/setup-python`, `actions/upload-artifact`
and `hashicorp/setup-terraform`, pinned to major versions. Dependabot can propose updates for free: add
`.github/dependabot.yml` with the `github-actions` ecosystem if you want that.

## One related file outside this folder

`optional-fix/ansible/.yamllint` (shipped beside this workflow, not applied for you) relaxes yamllint's
brace-spacing rule, because the Ansible roles use `{ key: value }` mappings that the default rule would reject.
Copy it over `ansible/.yamllint` if the yamllint step reports "too many spaces inside braces".
