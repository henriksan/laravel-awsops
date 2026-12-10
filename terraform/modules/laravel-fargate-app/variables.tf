variable "name" {
  type        = string
  description = "Short app name (2-20 characters: lowercase letters, digits and single hyphens; starts with a letter). Every resource name derives from it, and it doubles as the app id in the ops console (ops.aws.apps.{id})."

  validation {
    condition     = can(regex("^[a-z][a-z0-9-]{0,18}[a-z0-9]$", var.name)) && !strcontains(var.name, "--")
    error_message = "name must be 2-20 characters of lowercase letters, digits and single hyphens, start with a letter and not end with a hyphen; it doubles as the ops console app id."
  }
}

variable "tags" {
  type        = map(string)
  default     = {}
  description = "Tags added to every resource. Project = name is always added."
}

variable "domain_name" {
  type        = string
  description = "The app's public hostname (lowercase), e.g. shop.example.com."

  validation {
    condition     = can(regex("^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z]{2,63}$", var.domain_name))
    error_message = "domain_name must be a lowercase hostname such as shop.example.com."
  }
}

variable "ops_domain_name" {
  type        = string
  default     = null
  description = "Optional separate hostname for the ops console (lowercase). null: no separate ops hostname."

  validation {
    condition     = var.ops_domain_name == null || can(regex("^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z]{2,63}$", var.ops_domain_name))
    error_message = "ops_domain_name must be a lowercase hostname such as ops.shop.example.com."
  }
}

variable "certificate_arn" {
  type        = string
  default     = null
  description = "ARN of an existing ACM certificate for the hostnames. null: the module creates one and validates it in route53_zone_id."

  validation {
    condition     = var.certificate_arn != null || var.route53_zone_id != null
    error_message = "Give certificate_arn or route53_zone_id (to create and validate one)."
  }

  validation {
    condition     = var.certificate_arn == null || (startswith(coalesce(var.certificate_arn, "-"), "arn:") && strcontains(coalesce(var.certificate_arn, "-"), ":acm:"))
    error_message = "certificate_arn must be an ACM certificate ARN (arn:...:acm:...)."
  }
}

variable "route53_zone_id" {
  type        = string
  default     = null
  description = "Route 53 hosted zone for the hostnames' records and certificate validation. null: manage DNS elsewhere (then certificate_arn is required)."
}

variable "infra_mode" {
  type        = string
  default     = "minimal"
  description = "Infra mode: a key of the modes file (shipped: minimal, normal, baseline, production, max). Selects every size the override variables leave null."

  validation {
    condition     = contains(keys(local.infra_modes), var.infra_mode)
    error_message = "infra_mode must be one of the modes defined in the modes file (shipped: minimal, normal, baseline, production, max)."
  }
}

variable "infra_modes_file" {
  type        = string
  default     = null
  description = "Path to a root's own modes file, which replaces the module's infra-modes.json. Relative paths resolve against the working directory, so pass \"$${path.module}/infra-modes.json\" from a root. null: the shipped modes."
}

variable "web_cpu" {
  type        = number
  default     = null
  description = "Web task CPU units (1024 = 1 vCPU). null: the mode decides."
}

variable "web_memory" {
  type        = number
  default     = null
  description = "Web task memory in MiB. null: the mode decides."
}

variable "web_min_tasks" {
  type        = number
  default     = null
  description = "Minimum running web tasks. null: the mode decides."
}

variable "web_max_tasks" {
  type        = number
  default     = null
  description = "Maximum running web tasks under autoscaling. null: the mode decides."
}

variable "ops_cpu" {
  type        = number
  default     = null
  description = "Ops task (queue workers and scheduler) CPU units. null: the mode decides."
}

variable "ops_memory" {
  type        = number
  default     = null
  description = "Ops task memory in MiB. null: the mode decides."
}

variable "aurora_min_acu" {
  type        = number
  default     = null
  description = "Aurora Serverless v2 minimum capacity in ACU (database_type aurora). null: the mode decides."
}

variable "aurora_max_acu" {
  type        = number
  default     = null
  description = "Aurora Serverless v2 maximum capacity in ACU (database_type aurora). null: the mode decides."
}

variable "vpc_cidr" {
  type        = string
  default     = "10.0.0.0/16"
  description = "CIDR of the VPC the module creates (ignored with existing_vpc). Public, app and data subnets are /24s carved from it, so the prefix must be /20 or larger."

  validation {
    condition     = can(cidrnetmask(var.vpc_cidr)) && try(tonumber(split("/", var.vpc_cidr)[1]) <= 20, false)
    error_message = "vpc_cidr must be an IPv4 CIDR block with a prefix of /20 or larger (e.g. 10.0.0.0/16)."
  }
}

variable "existing_vpc" {
  type = object({
    vpc_id             = string
    public_subnet_ids  = list(string)
    private_subnet_ids = list(string)
    data_subnet_ids    = optional(list(string))
    nat_gateway_id     = optional(string)
  })
  default     = null
  description = "Plug into an existing VPC instead of creating one (null: create it). private_subnet_ids are the app subnets where tasks run; each must have an explicit route table that sends 0.0.0.0/0 to nat_gateway_id, the VPC's single public NAT gateway, whose IP becomes the static egress IP. The module creates no NAT gateway here and verifies the NAT and every app subnet's routes at plan. data_subnet_ids default to the app subnets."

  validation {
    condition     = var.existing_vpc == null || try(startswith(var.existing_vpc.vpc_id, "vpc-"), false)
    error_message = "existing_vpc.vpc_id must be a VPC id (vpc-...)."
  }

  validation {
    condition     = var.existing_vpc == null || try(length(var.existing_vpc.public_subnet_ids) >= 2 && length(var.existing_vpc.private_subnet_ids) >= 2, false)
    error_message = "An existing VPC needs at least 2 public and at least 2 private (app) subnets."
  }

  validation {
    condition     = var.existing_vpc == null || try(length(distinct(var.existing_vpc.private_subnet_ids)) == length(var.existing_vpc.private_subnet_ids), false)
    error_message = "existing_vpc.private_subnet_ids must not repeat a subnet."
  }

  validation {
    condition     = var.existing_vpc == null || try(var.existing_vpc.data_subnet_ids == null || length(var.existing_vpc.data_subnet_ids) >= 2, false)
    error_message = "existing_vpc.data_subnet_ids must be null (use the app subnets) or name at least 2 subnets."
  }

  validation {
    condition     = var.existing_vpc == null || try(var.existing_vpc.nat_gateway_id, null) != null
    error_message = "An existing VPC must name its NAT gateway (nat_gateway_id): exactly one NAT carries the app's egress and its IP is the static egress IP."
  }

  validation {
    condition     = var.existing_vpc == null || try(can(regex("^nat-[0-9a-f]{8,17}$", var.existing_vpc.nat_gateway_id)), false)
    error_message = "existing_vpc.nat_gateway_id must be a NAT gateway id (nat- followed by 8 to 17 hex digits)."
  }
}

variable "container_port" {
  type        = number
  default     = 8080
  description = "Port the app container listens on; the ALB forwards to it."

  validation {
    condition     = var.container_port >= 1024 && var.container_port <= 65535 && floor(var.container_port) == var.container_port
    error_message = "container_port must be an integer between 1024 and 65535."
  }
}

variable "database_type" {
  type        = string
  default     = "aurora"
  description = "Database: aurora (Aurora PostgreSQL Serverless v2), rds (RDS PostgreSQL) or existing (an existing database the module never manages; give existing_database). Switching on an applied stack is a migration: prevent_destroy refuses it at plan."

  validation {
    condition     = contains(["aurora", "rds", "existing"], var.database_type)
    error_message = "database_type must be one of aurora, rds or existing."
  }
}

variable "existing_database" {
  type = object({
    host                      = string
    port                      = optional(number, 5432)
    name                      = string
    secret_arn                = optional(string)
    aurora_cluster_identifier = optional(string)
  })
  default     = null
  description = "The existing database (database_type existing): host, port, database name, optionally the Secrets Manager secret holding its credentials and, for Aurora, its cluster identifier (for console reads). The module manages nothing of it and adds no rule to its security group: allow app_security_group_id there."

  validation {
    condition     = var.database_type != "existing" || var.existing_database != null
    error_message = "database_type existing needs existing_database (host and name at least)."
  }

  validation {
    condition     = try(var.existing_database.secret_arn, null) == null || strcontains(coalesce(try(var.existing_database.secret_arn, null), "-"), ":secretsmanager:")
    error_message = "existing_database.secret_arn must be a Secrets Manager secret ARN (arn:...:secretsmanager:...)."
  }
}

variable "database_name" {
  type        = string
  default     = "laravel"
  description = "Name of the database the module creates (aurora or rds)."

  validation {
    condition     = can(regex("^[a-z][a-z0-9_]{0,62}$", var.database_name))
    error_message = "database_name must start with a lowercase letter and hold only lowercase letters, digits and underscores (at most 63 characters)."
  }
}

variable "database_username" {
  type        = string
  default     = "laravel"
  description = "Master user name of the database the module creates (aurora or rds). Its password is managed by RDS in Secrets Manager and never passes through Terraform."

  validation {
    condition     = can(regex("^[a-z][a-z0-9_]{0,62}$", var.database_username)) && !contains(["postgres", "admin", "rdsadmin"], var.database_username)
    error_message = "database_username must start with a lowercase letter, hold only lowercase letters, digits and underscores, and not be a reserved name (postgres, admin, rdsadmin)."
  }
}

variable "database_engine_version" {
  type        = string
  default     = "17.5"
  description = "PostgreSQL engine version (aurora or rds); its major version picks the parameter group family."

  validation {
    condition     = can(regex("^[0-9]+(\\.[0-9]+)?$", var.database_engine_version))
    error_message = "database_engine_version must look like 17.5."
  }
}

variable "database_backup_retention_days" {
  type        = number
  default     = 7
  description = "Days of automated backups the database keeps (aurora or rds), 1-35."

  validation {
    condition     = var.database_backup_retention_days >= 1 && var.database_backup_retention_days <= 35 && floor(var.database_backup_retention_days) == var.database_backup_retention_days
    error_message = "database_backup_retention_days must be a whole number from 1 to 35."
  }
}

variable "rds_allocated_storage" {
  type        = number
  default     = 20
  description = "Initial storage in GiB of the RDS instance (database_type rds), at least 20."

  validation {
    condition     = var.rds_allocated_storage >= 20 && floor(var.rds_allocated_storage) == var.rds_allocated_storage
    error_message = "rds_allocated_storage must be a whole number of at least 20 GiB."
  }
}

variable "rds_max_allocated_storage" {
  type        = number
  default     = 100
  description = "Storage autoscaling ceiling in GiB of the RDS instance (database_type rds), at least rds_allocated_storage."

  validation {
    condition     = var.rds_max_allocated_storage >= var.rds_allocated_storage && floor(var.rds_max_allocated_storage) == var.rds_max_allocated_storage
    error_message = "rds_max_allocated_storage must be a whole number of at least rds_allocated_storage."
  }
}

variable "valkey_cache_enabled" {
  type        = bool
  default     = true
  description = "Create the encrypted Valkey cache replication group."
}

variable "valkey_queue_enabled" {
  type        = bool
  default     = false
  description = "Create a separate encrypted Valkey replication group for queues."
}

variable "valkey_engine_version" {
  type        = string
  default     = "8.2"
  description = "Valkey engine version; its major version picks the parameter group family."

  validation {
    condition     = can(regex("^[0-9]+\\.[0-9]+$", var.valkey_engine_version))
    error_message = "valkey_engine_version must look like 8.2."
  }
}

variable "s3_buckets" {
  type = map(object({
    versioning      = optional(bool, false)
    expiration_days = optional(number)
  }))
  default     = {}
  description = "Private, encrypted, TLS-only buckets, keyed by a short name; each is named <name>-<key>-<account id>. Bucket names include the account id, so the same name in two regions of one account collides."

  validation {
    condition     = alltrue([for k in keys(var.s3_buckets) : can(regex("^[a-z0-9][a-z0-9-]{0,16}[a-z0-9]$", k))])
    error_message = "s3_buckets keys must be 2-18 characters of lowercase letters, digits and hyphens, starting and ending with a letter or digit."
  }

  validation {
    condition     = alltrue([for v in values(var.s3_buckets) : v.expiration_days == null || try(v.expiration_days >= 1 && floor(v.expiration_days) == v.expiration_days, false)])
    error_message = "s3_buckets expiration_days must be null or a whole number of at least 1."
  }
}

variable "secret_arn" {
  type        = string
  default     = null
  description = "ARN of an existing Secrets Manager secret holding the app's secret env keys. null: the module creates an empty secret <name>/app; fill it before tasks start."

  validation {
    condition     = var.secret_arn == null || strcontains(coalesce(var.secret_arn, "-"), ":secretsmanager:")
    error_message = "secret_arn must be a Secrets Manager secret ARN (arn:...:secretsmanager:...)."
  }
}

variable "secret_keys" {
  type        = list(string)
  default     = ["APP_KEY"]
  description = "JSON keys of the app secret injected one by one as env vars of the same name. Tasks cannot start until the secret holds every key."

  validation {
    condition     = alltrue([for k in var.secret_keys : can(regex("^[A-Z_][A-Z0-9_]*$", k))])
    error_message = "secret_keys must be upper-case env names (A-Z, 0-9, _; not starting with a digit)."
  }

  validation {
    condition     = length(distinct(var.secret_keys)) == length(var.secret_keys)
    error_message = "secret_keys must not repeat a key."
  }
}

variable "github_repository" {
  type        = string
  default     = null
  description = "GitHub repository (owner/name) whose main branch may deploy through the OIDC deploy role. null: no deploy role."

  validation {
    condition     = var.github_repository == null || can(regex("^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$", coalesce(var.github_repository, "-")))
    error_message = "github_repository must be owner/name (letters, digits, _, . and -)."
  }
}

variable "github_oidc_provider_arn" {
  type        = string
  default     = null
  description = "ARN of the account's existing GitHub OIDC provider (token.actions.githubusercontent.com). null: the module creates it when github_repository is set."

  validation {
    condition     = var.github_oidc_provider_arn == null || strcontains(coalesce(var.github_oidc_provider_arn, "-"), ":oidc-provider/token.actions.githubusercontent.com")
    error_message = "github_oidc_provider_arn must be the ARN of the token.actions.githubusercontent.com OIDC provider."
  }
}

variable "console_read_role_enabled" {
  type        = bool
  default     = true
  description = "Create the console read role (<name>-console-read) granting the ops console's read operations (ECS, log queries, database and Valkey scoped to this app; metrics, alarms, cost and scaling reads account-wide)."
}

variable "console_read_trusted_role_arns" {
  type        = list(string)
  default     = []
  description = "IAM role ARNs (same or other account) of a hosting console allowed to assume the console read role, besides this app's ops task role."

  validation {
    condition     = alltrue([for arn in var.console_read_trusted_role_arns : can(regex("^arn:aws(-[a-z]+)*:iam::\\d{12}:role/[\\w+=,.@/-]{1,512}$", arn))])
    error_message = "console_read_trusted_role_arns must hold IAM role ARNs (arn:aws:iam::<account>:role/<name>)."
  }
}

variable "image" {
  type        = string
  default     = null
  description = "Container image both roles run (web and ops). null: <the module's ECR repository URL>:latest."
}

variable "cpu_architecture" {
  type        = string
  default     = "X86_64"
  description = "CPU architecture of the tasks: X86_64 or ARM64 (the image must match)."

  validation {
    condition     = contains(["X86_64", "ARM64"], var.cpu_architecture)
    error_message = "cpu_architecture must be X86_64 or ARM64."
  }
}

variable "health_check_path" {
  type        = string
  default     = "/up"
  description = "Path the load balancer health-checks on the web container (Laravel's /up by default); it must answer 200."

  validation {
    condition     = startswith(var.health_check_path, "/")
    error_message = "health_check_path must start with /."
  }
}

variable "environment" {
  type        = map(string)
  default     = {}
  description = "Plain environment variables of both roles. Task definitions are readable, so nothing secret belongs here: put secrets in the app secret (secret_keys). Database and Valkey connection settings are added by the module."

  validation {
    condition     = alltrue([for k in keys(var.environment) : can(regex("^[A-Z_][A-Z0-9_]*$", k))])
    error_message = "environment keys must be upper-case env names (A-Z, 0-9, _; not starting with a digit)."
  }

  validation {
    condition     = !contains(keys(var.environment), "CONTAINER_ROLE")
    error_message = "CONTAINER_ROLE is set by the module (web or ops); do not set it in environment."
  }

  validation {
    condition     = length(setintersection(toset(keys(var.environment)), toset(var.secret_keys))) == 0
    error_message = "An environment key is also in secret_keys: the app secret provides it; remove it from environment."
  }

  validation {
    condition     = alltrue([for k in keys(var.environment) : !can(regex("(SECRET|PASSWORD|TOKEN|PRIVATE|CREDENTIAL)|(^|_)KEY$", k))])
    error_message = "An environment key looks secret: put it in the app secret (secret_keys); task definitions are readable."
  }
}

variable "log_retention_days" {
  type        = number
  default     = 90
  description = "Days CloudWatch keeps the app's logs (one of CloudWatch's allowed retention values)."

  validation {
    condition     = contains([1, 3, 5, 7, 14, 30, 60, 90, 120, 150, 180, 365, 400, 545, 731, 1096, 1827, 2192, 2557, 2922, 3288, 3653], var.log_retention_days)
    error_message = "log_retention_days must be one of CloudWatch's values: 1, 3, 5, 7, 14, 30, 60, 90, 120, 150, 180, 365, 400, 545, 731, 1096, 1827, 2192, 2557, 2922, 3288 or 3653."
  }
}

variable "autoscaling_cpu_target" {
  type        = number
  default     = 50
  description = "Average CPU utilisation (percent) web autoscaling keeps, 10-90."

  validation {
    condition     = var.autoscaling_cpu_target >= 10 && var.autoscaling_cpu_target <= 90
    error_message = "autoscaling_cpu_target must be between 10 and 90."
  }
}

variable "autoscaling_requests_per_target" {
  type        = number
  default     = 300
  description = "Load balancer requests per web task (per minute) web autoscaling keeps, at least 1."

  validation {
    condition     = var.autoscaling_requests_per_target >= 1
    error_message = "autoscaling_requests_per_target must be at least 1."
  }
}

variable "global_accelerator_enabled" {
  type        = bool
  default     = false
  description = "Put a Global Accelerator (two static anycast IPs, kept with prevent_destroy) in front of the load balancer; the DNS aliases then point to it."
}

variable "alarms_enabled" {
  type        = bool
  default     = true
  description = "Create the CloudWatch alarms (named <name>-ops-..., the prefix the ops console lists)."
}

variable "alarm_actions" {
  type        = list(string)
  default     = []
  description = "ARNs (e.g. SNS topics) notified when an alarm fires and when it clears. []: alarms without actions."

  validation {
    condition     = alltrue([for a in var.alarm_actions : startswith(a, "arn:")])
    error_message = "alarm_actions must hold ARNs (arn:...)."
  }
}

variable "queue_names" {
  type        = list(string)
  default     = ["default"]
  description = "Queue names the ops workers process; the console lists their depth (ops_aws_app queues and ops_registry aws_queues). At most 20."

  validation {
    condition     = length(var.queue_names) <= 20 && alltrue([for q in var.queue_names : can(regex("^[A-Za-z0-9_:.\\-]{1,255}$", q))])
    error_message = "queue_names must hold at most 20 names of 1-255 letters, digits, '_', ':', '.' or '-'."
  }
}

variable "db_dump_enabled" {
  type        = bool
  default     = false
  description = "Developer database dumps (the scaffolded aws-db-dump.yml): a <name>-db-dump task running pg_dump encrypted to a developer's RSA public key, a private <name>-db-dumps-<account> bucket that forgets objects after one day, and deploy-role rights to run that task and presign its objects. Needs the database's credentials."

  validation {
    condition     = !var.db_dump_enabled || var.database_type != "existing" || try(var.existing_database.secret_arn, null) != null
    error_message = "db_dump_enabled needs the database credentials: an aurora or rds database, or existing_database.secret_arn."
  }
}
