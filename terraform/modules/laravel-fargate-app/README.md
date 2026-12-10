# laravel-fargate-app

A Terraform module that runs one Laravel app on AWS Fargate, in the shape the
`laravel-awsops` ops console reads: one image serving two roles (web and ops),
a database that is never wiped, encrypted Valkey, private buckets, one secret,
least-privilege roles, CloudWatch alarms, and outputs you paste into the console's
config.

## What it builds

- **Network:** one VPC over three availability zones with public, app and data
  tiers, exactly one NAT gateway (its Elastic IP is the static egress IP) and an S3
  gateway endpoint. Or it plugs into an existing VPC and verifies its egress (see
  *Existing VPC*).
- **Database:** Aurora PostgreSQL Serverless v2 (default) or RDS PostgreSQL, both
  encrypted, TLS-only, not public, with deletion protection, a final snapshot and
  `prevent_destroy`. Or an existing database the module never manages.
- **Valkey:** an encrypted cache (on by default) and an optional separate queue
  group (`noeviction`), TLS only, reachable only from the app tier.
- **Buckets:** private, encrypted, TLS-only S3 buckets, never force-destroyed.
- **Secret:** one Secrets Manager secret (`<name>/app`), created empty or
  referenced. Its keys are injected one by one as env vars.
- **Compute:** an ECR repository (scanned on push), one ECS cluster with Container
  Insights, and two services from one image. `CONTAINER_ROLE=web` serves HTTP and
  autoscales on CPU and requests; `CONTAINER_ROLE=ops` runs queue workers and the
  scheduler as exactly one task (stop before start). No task gets a public IP.
- **Edge:** a TLS 1.3 Application Load Balancer (HTTP redirects to HTTPS), an ACM
  certificate created and DNS-validated or given, Route 53 aliases and an optional
  Global Accelerator.
- **IAM:** an execution role, web and ops task roles, an optional GitHub OIDC
  deploy role, and the console read role.
- **Alarms:** CloudWatch alarms named `<name>-ops-...` for the resources that exist.

## House rules

- **Exactly one NAT gateway carries the app's egress**, and its IP is the static
  egress IP: a created Elastic IP kept with `prevent_destroy`, or a verified
  existing NAT. No variable or mode changes the count.
- **The database is never wiped:** deletion protection, a final snapshot,
  `prevent_destroy` and no `apply_immediately`. Switching `database_type` on an
  applied stack is a migration; `prevent_destroy` refuses it at plan.
- **Buckets are private:** all four public-access blocks on, ACLs disabled
  (`BucketOwnerEnforced`), plain HTTP denied.
- **No secret values in Terraform:** no secret version, no passwords, no auth
  tokens. Database credentials are managed by RDS; the app secret is filled outside
  Terraform; plain `environment` refuses names that look secret.

## Usage

See [`../../examples/minimal`](../../examples/minimal) for a complete root.

```hcl
provider "aws" {
  region = "eu-west-1"
}

provider "aws" {
  alias  = "us_west_2"
  region = "us-west-2"
}

module "app" {
  source = "path/to/terraform/modules/laravel-fargate-app"

  providers = {
    aws           = aws
    aws.us_west_2 = aws.us_west_2
  }

  name            = "shop"
  domain_name     = "shop.example.com"
  route53_zone_id = "Z0123456789EXAMPLE"
  infra_mode      = "minimal"
}
```

Both providers must be passed, even when the Global Accelerator is off. The
`aws.us_west_2` provider must be configured for `us-west-2` when
`global_accelerator_enabled = true` (the Global Accelerator API exists only there).

## Inputs

| Name | Type | Default | Description |
|---|---|---|---|
| `name` | `string` | required | Short app name (2-20 characters: lowercase letters, digits and single hyphens; starts with a letter). Every resource name derives from it, and it doubles as the app id in the ops console (ops.aws.apps.{id}). |
| `tags` | `map(string)` | `{}` | Tags added to every resource. Project = name is always added. |
| `domain_name` | `string` | required | The app's public hostname (lowercase), e.g. shop.example.com. |
| `ops_domain_name` | `string` | `null` | Optional separate hostname for the ops console (lowercase). null: no separate ops hostname. |
| `certificate_arn` | `string` | `null` | ARN of an existing ACM certificate for the hostnames. null: the module creates one and validates it in route53_zone_id. |
| `route53_zone_id` | `string` | `null` | Route 53 hosted zone for the hostnames' records and certificate validation. null: manage DNS elsewhere (then certificate_arn is required). |
| `infra_mode` | `string` | `"minimal"` | Infra mode: a key of the modes file (shipped: minimal, normal, baseline, production, max). Selects every size the override variables leave null. |
| `infra_modes_file` | `string` | `null` | Path to a root's own modes file, which replaces the module's infra-modes.json. Relative paths resolve against the working directory, so pass \"$${path.module}/infra-modes.json\" from a root. null: the shipped modes. |
| `web_cpu` | `number` | `null` | Web task CPU units (1024 = 1 vCPU). null: the mode decides. |
| `web_memory` | `number` | `null` | Web task memory in MiB. null: the mode decides. |
| `web_min_tasks` | `number` | `null` | Minimum running web tasks. null: the mode decides. |
| `web_max_tasks` | `number` | `null` | Maximum running web tasks under autoscaling. null: the mode decides. |
| `ops_cpu` | `number` | `null` | Ops task (queue workers and scheduler) CPU units. null: the mode decides. |
| `ops_memory` | `number` | `null` | Ops task memory in MiB. null: the mode decides. |
| `aurora_min_acu` | `number` | `null` | Aurora Serverless v2 minimum capacity in ACU (database_type aurora). null: the mode decides. |
| `aurora_max_acu` | `number` | `null` | Aurora Serverless v2 maximum capacity in ACU (database_type aurora). null: the mode decides. |
| `vpc_cidr` | `string` | `"10.0.0.0/16"` | CIDR of the VPC the module creates (ignored with existing_vpc). Public, app and data subnets are /24s carved from it, so the prefix must be /20 or larger. |
| `existing_vpc` | `object` | `null` | Plug into an existing VPC instead of creating one (null: create it). private_subnet_ids are the app subnets where tasks run; each must have an explicit route table that sends 0.0.0.0/0 to nat_gateway_id, the VPC's single public NAT gateway, whose IP becomes the static egress IP. The module creates no NAT gateway here and verifies the NAT and every app subnet's routes at plan. data_subnet_ids default to the app subnets. |
| `container_port` | `number` | `8080` | Port the app container listens on; the ALB forwards to it. |
| `database_type` | `string` | `"aurora"` | Database: aurora (Aurora PostgreSQL Serverless v2), rds (RDS PostgreSQL) or existing (an existing database the module never manages; give existing_database). Switching on an applied stack is a migration: prevent_destroy refuses it at plan. |
| `existing_database` | `object` | `null` | The existing database (database_type existing): host, port, database name, optionally the Secrets Manager secret holding its credentials and, for Aurora, its cluster identifier (for console reads). The module manages nothing of it and adds no rule to its security group: allow app_security_group_id there. |
| `database_name` | `string` | `"laravel"` | Name of the database the module creates (aurora or rds). |
| `database_username` | `string` | `"laravel"` | Master user name of the database the module creates (aurora or rds). Its password is managed by RDS in Secrets Manager and never passes through Terraform. |
| `database_engine_version` | `string` | `"17.5"` | PostgreSQL engine version (aurora or rds); its major version picks the parameter group family. |
| `database_backup_retention_days` | `number` | `7` | Days of automated backups the database keeps (aurora or rds), 1-35. |
| `rds_allocated_storage` | `number` | `20` | Initial storage in GiB of the RDS instance (database_type rds), at least 20. |
| `rds_max_allocated_storage` | `number` | `100` | Storage autoscaling ceiling in GiB of the RDS instance (database_type rds), at least rds_allocated_storage. |
| `valkey_cache_enabled` | `bool` | `true` | Create the encrypted Valkey cache replication group. |
| `valkey_queue_enabled` | `bool` | `false` | Create a separate encrypted Valkey replication group for queues. |
| `valkey_engine_version` | `string` | `"8.2"` | Valkey engine version; its major version picks the parameter group family. |
| `s3_buckets` | `map(object)` | `{}` | Private, encrypted, TLS-only buckets, keyed by a short name; each is named <name>-<key>-<account id>. Bucket names include the account id, so the same name in two regions of one account collides. |
| `secret_arn` | `string` | `null` | ARN of an existing Secrets Manager secret holding the app's secret env keys. null: the module creates an empty secret <name>/app; fill it before tasks start. |
| `secret_keys` | `list(string)` | `["APP_KEY"]` | JSON keys of the app secret injected one by one as env vars of the same name. Tasks cannot start until the secret holds every key. |
| `github_repository` | `string` | `null` | GitHub repository (owner/name) whose main branch may deploy through the OIDC deploy role. null: no deploy role. |
| `github_oidc_provider_arn` | `string` | `null` | ARN of the account's existing GitHub OIDC provider (token.actions.githubusercontent.com). null: the module creates it when github_repository is set. |
| `console_read_role_enabled` | `bool` | `true` | Create the console read role (<name>-console-read) granting the ops console's read operations (ECS, log queries, database and Valkey scoped to this app; metrics, alarms, cost and scaling reads account-wide). |
| `console_read_trusted_role_arns` | `list(string)` | `[]` | IAM role ARNs (same or other account) of a hosting console allowed to assume the console read role, besides this app's ops task role. |
| `image` | `string` | `null` | Container image both roles run (web and ops). null: <the module's ECR repository URL>:latest. |
| `cpu_architecture` | `string` | `"X86_64"` | CPU architecture of the tasks: X86_64 or ARM64 (the image must match). |
| `health_check_path` | `string` | `"/up"` | Path the load balancer health-checks on the web container (Laravel's /up by default); it must answer 200. |
| `environment` | `map(string)` | `{}` | Plain environment variables of both roles. Task definitions are readable, so nothing secret belongs here: put secrets in the app secret (secret_keys). Database and Valkey connection settings are added by the module. |
| `log_retention_days` | `number` | `90` | Days CloudWatch keeps the app's logs (one of CloudWatch's allowed retention values). |
| `autoscaling_cpu_target` | `number` | `50` | Average CPU utilisation (percent) web autoscaling keeps, 10-90. |
| `autoscaling_requests_per_target` | `number` | `300` | Load balancer requests per web task (per minute) web autoscaling keeps, at least 1. |
| `global_accelerator_enabled` | `bool` | `false` | Put a Global Accelerator (two static anycast IPs, kept with prevent_destroy) in front of the load balancer; the DNS aliases then point to it. |
| `alarms_enabled` | `bool` | `true` | Create the CloudWatch alarms (named <name>-ops-..., the prefix the ops console lists). |
| `alarm_actions` | `list(string)` | `[]` | ARNs (e.g. SNS topics) notified when an alarm fires and when it clears. []: alarms without actions. |
| `queue_names` | `list(string)` | `["default"]` | Queue names the ops workers process; the console lists their depth (ops_aws_app queues and ops_registry aws_queues). At most 20. |
| `db_dump_enabled` | `bool` | `false` | Developer database dumps (the scaffolded aws-db-dump.yml): a <name>-db-dump task running pg_dump encrypted to a developer's RSA public key, a private <name>-db-dumps-<account> bucket that forgets objects after one day, and deploy-role rights to run that task and presign its objects. Needs the database's credentials. |

## Outputs

| Name | Description |
|---|---|
| `infra_mode` | The infra mode in force. |
| `sizes` | Resolved sizes: the overridable values (override variable or mode) and the mode-only values. |
| `vpc_id` | The VPC the app runs in (created, or the existing one). |
| `public_subnet_ids` | Public subnets (load balancer and NAT gateway). |
| `private_subnet_ids` | The app subnets where tasks run; all of them egress through the one NAT gateway. |
| `data_subnet_ids` | Subnets for the database and caches (isolated when created; the app subnets by default in an existing VPC). |
| `nat_gateway_ids` | The one NAT gateway the app subnets egress through (created, or the verified existing one). |
| `nat_public_ip` | The static egress IP (allow-list it with partners): the created NAT's Elastic IP, or the verified existing NAT's public IP. |
| `app_security_group_id` | Security group of the app tasks; allow it on an existing database. |
| `database_endpoint` | Database host: the Aurora writer endpoint, the RDS address, or the existing host. |
| `database_port` | Database port. |
| `database_name` | Database name. |
| `database_secret_arn` | ARN of the Secrets Manager secret holding the database credentials (RDS-managed, or the existing database's); null when an existing database names none. |
| `valkey_cache_endpoint` | Primary endpoint of the Valkey cache (TLS, port 6379); null when disabled. |
| `valkey_queue_endpoint` | Primary endpoint of the Valkey queue group (TLS, port 6379); null when disabled. |
| `bucket_names` | Bucket names by key. |
| `app_secret_arn` | ARN of the app secret (created empty, or the referenced one). |
| `execution_role_arn` | ARN of the task execution role. |
| `web_task_role_arn` | ARN of the web task role. |
| `ops_task_role_arn` | ARN of the ops task role. |
| `github_deploy_role_arn` | ARN of the GitHub OIDC deploy role (main branch only); null without github_repository. |
| `console_read_role_arn` | ARN of the console read role (the role_arn of ops.aws.apps.<id>); null when disabled. |
| `cluster_name` | ECS cluster name. |
| `web_service_name` | ECS service of the web role. |
| `ops_service_name` | ECS service of the ops role (queue workers and scheduler; one task). |
| `log_group_name` | CloudWatch log group of both roles (stream prefixes web and ops). |
| `ecr_repository_url` | ECR repository URL; deploys push the image here. |
| `load_balancer_dns_name` | DNS name of the load balancer. |
| `load_balancer_arn_suffix` | ARN suffix of the load balancer (CloudWatch LoadBalancer dimension). |
| `global_accelerator_ips` | The Global Accelerator's static inbound IPs; [] when it is off. |
| `global_accelerator_dns_name` | DNS name of the Global Accelerator; null when it is off. |
| `web_url` | The app's public URL. |
| `ops_url` | The ops console's URL on its own hostname; null without ops_domain_name. |
| `ops_aws_app` | The app's entry for the ops console, in exactly the ops.aws.apps.<name> shape (set redis_prefix on queues yourself if the app uses one). |
| `ops_registry` | The app's row for the ops console's app registry: cluster, services, log groups, queues and the read role. |
| `db_dump_task_family` | The developer dump task family; null when db_dump_enabled is off. |
| `db_dump_bucket_name` | The private bucket the dump task writes encrypted dumps to (objects expire after a day); null when db_dump_enabled is off. |
| `security_posture` | Security properties read from the planned resources themselves (not from inputs), so roots can assert the house rules against their own plan. Holds no secret values. |

## Infra modes

`infra_mode` picks one of five sizes from `infra-modes.json`. The ops console reads
the same file shape, so it can show and switch the modes.

| Key | `minimal` | `normal` | `baseline` | `production` | `max` |
|---|---|---|---|---|---|
| `web_cpu` | 512 | 1024 | 2048 | 4096 | 4096 |
| `web_memory` | 1024 | 2048 | 4096 | 8192 | 8192 |
| `web_min_tasks` | 1 | 1 | 2 | 3 | 4 |
| `web_max_tasks` | 2 | 2 | 6 | 12 | 40 |
| `ops_cpu` | 512 | 1024 | 1024 | 2048 | 4096 |
| `ops_memory` | 2048 | 2048 | 2048 | 4096 | 8192 |
| `aurora_min_acu` | 0.5 | 0.5 | 0.5 | 2 | 4 |
| `aurora_max_acu` | 4 | 8 | 32 | 64 | 256 |
| `aurora_reader` | false | false | false | false | true |
| `rds_instance_class` | db.t4g.micro | db.t4g.small | db.t4g.medium | db.r7g.large | db.r7g.2xlarge |
| `rds_multi_az` | false | false | false | true | true |
| `redis_node_type` | cache.t4g.micro | cache.t4g.small | cache.t4g.small | cache.r7g.large | cache.r7g.xlarge |
| `redis_replicas` | 0 | 0 | 0 | 1 | 1 |
| `redis_queue_node_type` | cache.t4g.micro | cache.t4g.small | cache.t4g.small | cache.r7g.large | cache.r7g.xlarge |
| `redis_queue_replicas` | 0 | 0 | 0 | 1 | 1 |

- `infra_modes_file` replaces the shipped file with your own. A custom file must
  carry every key above in every mode (keys starting with `_`, `//` or `$` are
  comments).
- The override variables are named like the keys (`web_cpu`, `web_memory`,
  `web_min_tasks`, `web_max_tasks`, `ops_cpu`, `ops_memory`, `aurora_min_acu`,
  `aurora_max_acu`). An override wins over the mode.
- `aurora_*` keys apply to `database_type = "aurora"`, `rds_*` keys to `"rds"`.

## Console mapping

- `ops_aws_app` is the app's entry in exactly the `ops.aws.apps.<name>` shape
  (`role_arn`, `cluster`, `services`, `self_service`, `node_health`, `queues`,
  `redis_groups`, `aurora_cluster`, `alarm_prefixes`, `cost_filters`, `secrets`).
  `ops_registry` is the app's row for the console's app registry (`aws_cluster`,
  `aws_services`, `aws_log_groups`, `aws_queues`, `aws_role_arn`).
- The Valkey `redis_connection` names are `default` (the cache) and `queue` (the
  queue group). Define Laravel redis connections with those names, with TLS on
  (`tls://` or `scheme = tls`): the groups accept TLS only.
- If your app sets a redis key prefix, set `redis_prefix` on the queues entry
  yourself; the module does not know it.
- Costs are filtered on the `Project` tag (always `Project = <name>`). Activate it
  as a cost-allocation tag in the Billing console, or cost reads stay empty.
- The console refuses an app secret whose name contains `database` or ends in
  `-db` (`ForbiddenSecretName`); keep `name` and `secret_arn` clear of those.

## Security posture

`security_posture` reports the security-relevant values of the planned resources
themselves, never the inputs: NAT, EIP and app-route counts and the egress NAT ids;
per bucket the four public-access flags, object ownership, SSE algorithms, the
TLS-only deny, the number of Allow statements and `force_destroy`; the database's
storage encryption, public access, deletion protection, final-snapshot setting and
data-tier ingress CIDRs; Valkey encryption per group; ECR scanning and encryption;
and the decoded action and resource sets of the task, execution, console-read and
deploy policies. It holds no secret values.

A root re-exports it and asserts the house rules in `terraform test` against its
own mocked plan, for example:

```hcl
run "buckets_are_private" {
  command = plan

  assert {
    condition     = alltrue([for b in values(output.security_posture.buckets) : b.block_public_acls && b.restrict_public_buckets])
    error_message = "Every bucket blocks public access."
  }
}
```

See `../../examples/minimal/tests/plan.tftest.hcl`. The egress NAT id is unknown
at plan on the create path: assert its length, not its value. The execution role's
database-secret policy is left out on purpose (its ARN is generated by AWS).

## The read role

`<name>-console-read` (`console_read_role_enabled`, on by default) grants exactly
the console's read operations. ECS services and tasks (this cluster), starting and
filtering log queries (this app's log groups and Container Insights), this app's
database and its Valkey groups are scoped to this app. The rest is **account-wide**
(`Resource = "*"`; these APIs mostly lack resource-level permissions): CloudWatch
`GetMetricData`, `DescribeAlarms` and `DescribeAlarmHistory`, Cost Explorer
`GetCostAndUsage` and `GetCostForecast`, Application Auto Scaling `Describe*`, and
Logs `GetQueryResults` and `StopQuery`.

It never grants `ecs:DescribeTaskDefinition` (it returns env values), Secrets
Manager, SSM parameters, KMS, `iam:PassRole` or any write.

- **Same account:** this app's ops task role may assume it (the ops task role
  gets only `sts:AssumeRole` on it; the web task role gets nothing of it).
- **Cross account:** add a hosting console's role ARN to
  `console_read_trusted_role_arns`.
- There is no `sts:ExternalId` condition: the console sends none. The trust
  requires the session name `laravel-awsops-*`, which is what the console uses.

## Not granted

- **The hosting console's writes** (restarts, scaling, secret updates) are not
  granted by this module. Grant them separately if a console should change this
  app.
- **Terraform apply** is not granted to the GitHub deploy role. It deploys only:
  image push, task-definition register, service update, run and stop task, log
  reads, and passing this app's three roles to ECS (plus, with `db_dump_enabled`,
  the dump task, its role and its downloads).

## First apply

1. Fill the app secret (`<name>/app`) with every key in `secret_keys` before tasks
   start; they cannot start without them.
2. Push an image to `ecr_repository_url` (or set `image`).
3. An "Invalid principal" error on the first apply comes from IAM's eventual
   consistency with a freshly created role: apply again.

## Existing VPC

- `existing_vpc.nat_gateway_id` is required.
- The plan fails unless that NAT is a public, available, zonal NAT in the VPC
  without secondary IPs (a regional NAT is refused: it sends traffic from one
  Elastic IP per availability zone), and every app subnet (`private_subnet_ids`) has an explicit route
  table whose `0.0.0.0/0` goes to that NAT and that has no `::/0` route.
- The static egress IP (`nat_public_ip`) is read from the NAT.
- The module never adds a NAT or a route to the VPC.
- Other NAT gateways elsewhere in a shared VPC are not checked; only the app
  subnets' egress decides the app's source IP.

## Existing database

With `database_type = "existing"` the module manages nothing of the database and
adds no rule to its security group: allow `app_security_group_id` on port 5432
there yourself.

## Developer database dumps

Off by default. `db_dump_enabled = true` adds what the scaffolded
`.github/workflows/aws-db-dump.yml` needs to hand a developer a copy of the
database:

- **A task family `<name>-db-dump`** running `postgres:<major>-alpine` (from the
  public ECR mirror). It runs `pg_dump --format=custom`, encrypts the dump with a
  random AES-256 key, encrypts that key (RSA-OAEP-SHA256) to the public key the
  developer made for this run (`DUMP_PUBLIC_KEY`), and uploads only the two
  ciphertexts under `DUMP_PREFIX`. The private key never leaves the developer's
  computer. Credentials come from the database secret through the execution role.
- **A bucket `<name>-db-dumps-<account>`**: private (all four public-access flags,
  `BucketOwnerEnforced`), SSE `AES256`, TLS-only, never force-destroyed, and every
  object (and incomplete upload) expires after one day. It appears in
  `security_posture.buckets` as `_db_dumps`.
- **A task role `<name>-db-dump-task`** with `s3:PutObject` on that bucket's
  objects only.
- **Three deploy-role rights, only with the flag on:** `ecs:RunTask` on the
  `<name>-db-dump` family (still only in this cluster), `iam:PassRole` for
  `<name>-db-dump-task` (still only to ECS tasks), and `s3:GetObject` on the dump
  objects (`DumpDownloads`) so the workflow can presign the download links.

With `database_type = "existing"`, `existing_database.secret_arn` is required (the
plan fails otherwise), and `database_engine_version` should name the existing
database's major version: it picks the `pg_dump` image (`17.5` → `postgres:17-alpine`).

## GitHub

The deploy role trusts the `main` branch of `github_repository` only
(`repo:<owner>/<name>:ref:refs/heads/main`, no wildcard). A workflow job that uses
a GitHub environment presents a different `sub`
(`repo:<owner>/<name>:environment:<env>`) and is refused. Give
`github_oidc_provider_arn` when the account already has the GitHub OIDC provider.

## Testing

```bash
terraform init -backend=false
terraform test
```

The tests run against mocked providers with `command = plan`; nothing touches
AWS. Terraform 1.11 or later runs the full suite.
