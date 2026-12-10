output "infra_mode" {
  description = "The infra mode in force."
  value       = var.infra_mode
}

output "sizes" {
  description = "Resolved sizes: the overridable values (override variable or mode) and the mode-only values."
  value = {
    web_cpu               = local.web_cpu
    web_memory            = local.web_memory
    web_min_tasks         = local.web_min_tasks
    web_max_tasks         = local.web_max_tasks
    ops_cpu               = local.ops_cpu
    ops_memory            = local.ops_memory
    aurora_min_acu        = local.aurora_min_acu
    aurora_max_acu        = local.aurora_max_acu
    aurora_reader         = local.aurora_reader
    rds_instance_class    = local.rds_instance_class
    rds_multi_az          = local.rds_multi_az
    redis_node_type       = local.redis_node_type
    redis_replicas        = local.redis_replicas
    redis_queue_node_type = local.redis_queue_node_type
    redis_queue_replicas  = local.redis_queue_replicas
  }

  precondition {
    condition     = local.web_min_tasks >= 1
    error_message = "web_min_tasks must be at least 1."
  }

  precondition {
    condition     = local.web_min_tasks <= local.web_max_tasks
    error_message = "web_min_tasks exceeds web_max_tasks."
  }

  precondition {
    condition     = local.aurora_min_acu <= local.aurora_max_acu
    error_message = "aurora_min_acu exceeds aurora_max_acu."
  }
}

output "vpc_id" {
  description = "The VPC the app runs in (created, or the existing one)."
  value       = local.vpc_id
}

output "public_subnet_ids" {
  description = "Public subnets (load balancer and NAT gateway)."
  value       = local.public_subnet_ids
}

output "private_subnet_ids" {
  description = "The app subnets where tasks run; all of them egress through the one NAT gateway."
  value       = local.app_subnet_ids
}

output "data_subnet_ids" {
  description = "Subnets for the database and caches (isolated when created; the app subnets by default in an existing VPC)."
  value       = local.data_subnet_ids
}

output "nat_gateway_ids" {
  description = "The one NAT gateway the app subnets egress through (created, or the verified existing one)."
  value       = local.nat_gateway_ids

  precondition {
    condition     = length(local.nat_gateway_ids) == 1
    error_message = "Exactly one NAT gateway carries the app's egress."
  }
}

output "nat_public_ip" {
  description = "The static egress IP (allow-list it with partners): the created NAT's Elastic IP, or the verified existing NAT's public IP."
  value       = local.egress_ip
}

output "app_security_group_id" {
  description = "Security group of the app tasks; allow it on an existing database."
  value       = aws_security_group.app.id
}

output "database_endpoint" {
  description = "Database host: the Aurora writer endpoint, the RDS address, or the existing host."
  value       = local.database_host
}

output "database_port" {
  description = "Database port."
  value       = local.database_port
}

output "database_name" {
  description = "Database name."
  value       = local.database_name_effective
}

output "database_secret_arn" {
  description = "ARN of the Secrets Manager secret holding the database credentials (RDS-managed, or the existing database's); null when an existing database names none."
  value       = local.database_secret_arn
}

output "valkey_cache_endpoint" {
  description = "Primary endpoint of the Valkey cache (TLS, port 6379); null when disabled."
  value       = var.valkey_cache_enabled ? aws_elasticache_replication_group.cache[0].primary_endpoint_address : null
}

output "valkey_queue_endpoint" {
  description = "Primary endpoint of the Valkey queue group (TLS, port 6379); null when disabled."
  value       = var.valkey_queue_enabled ? aws_elasticache_replication_group.queue[0].primary_endpoint_address : null
}

output "bucket_names" {
  description = "Bucket names by key."
  value       = { for k, b in aws_s3_bucket.this : k => b.bucket }
}

output "app_secret_arn" {
  description = "ARN of the app secret (created empty, or the referenced one)."
  value       = local.app_secret_arn
}

output "execution_role_arn" {
  description = "ARN of the task execution role."
  value       = aws_iam_role.execution.arn
}

output "web_task_role_arn" {
  description = "ARN of the web task role."
  value       = aws_iam_role.web_task.arn
}

output "ops_task_role_arn" {
  description = "ARN of the ops task role."
  value       = aws_iam_role.ops_task.arn
}

output "github_deploy_role_arn" {
  description = "ARN of the GitHub OIDC deploy role (main branch only); null without github_repository."
  value       = var.github_repository != null ? aws_iam_role.github_deploy[0].arn : null
}

output "console_read_role_arn" {
  description = "ARN of the console read role (the role_arn of ops.aws.apps.<id>); null when disabled."
  value       = var.console_read_role_enabled ? aws_iam_role.console_read[0].arn : null
}

output "cluster_name" {
  description = "ECS cluster name."
  value       = aws_ecs_cluster.this.name
}

output "web_service_name" {
  description = "ECS service of the web role."
  value       = aws_ecs_service.web.name
}

output "ops_service_name" {
  description = "ECS service of the ops role (queue workers and scheduler; one task)."
  value       = aws_ecs_service.ops.name
}

output "log_group_name" {
  description = "CloudWatch log group of both roles (stream prefixes web and ops)."
  value       = aws_cloudwatch_log_group.app.name
}

output "ecr_repository_url" {
  description = "ECR repository URL; deploys push the image here."
  value       = aws_ecr_repository.this.repository_url
}

output "load_balancer_dns_name" {
  description = "DNS name of the load balancer."
  value       = aws_lb.this.dns_name
}

output "load_balancer_arn_suffix" {
  description = "ARN suffix of the load balancer (CloudWatch LoadBalancer dimension)."
  value       = aws_lb.this.arn_suffix
}

output "global_accelerator_ips" {
  description = "The Global Accelerator's static inbound IPs; [] when it is off."
  value       = var.global_accelerator_enabled ? flatten(aws_globalaccelerator_accelerator.this[0].ip_sets[*].ip_addresses) : []
}

output "global_accelerator_dns_name" {
  description = "DNS name of the Global Accelerator; null when it is off."
  value       = var.global_accelerator_enabled ? aws_globalaccelerator_accelerator.this[0].dns_name : null
}

output "web_url" {
  description = "The app's public URL."
  value       = "https://${var.domain_name}"
}

output "ops_url" {
  description = "The ops console's URL on its own hostname; null without ops_domain_name."
  value       = var.ops_domain_name != null ? "https://${var.ops_domain_name}" : null
}

output "ops_aws_app" {
  description = "The app's entry for the ops console, in exactly the ops.aws.apps.<name> shape (set redis_prefix on queues yourself if the app uses one)."
  value = {
    role_arn = var.console_read_role_enabled ? local.console_read_role_arn : null
    cluster  = local.cluster_name
    services = {
      web = { label = "Web", service = local.web_service_name, container = "web", log_group = local.log_group_name, stream_prefix = "web/" }
      ops = { label = "Ops", service = local.ops_service_name, container = "ops", log_group = local.log_group_name, stream_prefix = "ops/" }
    }
    self_service = "ops"
    node_health  = { log_group = local.container_insights_log_group, load_balancer = aws_lb.this.arn_suffix }
    queues = local.valkey_enabled ? {
      default = { label = "Queues", redis_connection = var.valkey_queue_enabled ? "queue" : "default", queues = var.queue_names }
    } : {}
    redis_groups = merge(
      var.valkey_cache_enabled ? { cache = { label = "Valkey cache", replication_group = local.cache_group_id, redis_connection = "default" } } : {},
      var.valkey_queue_enabled ? { queue = { label = "Valkey queue", replication_group = local.queue_group_id, redis_connection = "queue" } } : {},
    )
    aurora_cluster = local.aurora_cluster_id
    alarm_prefixes = [local.alarm_prefix]
    cost_filters   = { tags = { Project = [var.name] } }
    secrets        = { app = { label = "App settings", secret = local.app_secret_id, restart_service = "web", note = null } }
  }
}

output "ops_registry" {
  description = "The app's row for the ops console's app registry: cluster, services, log groups, queues and the read role."
  value = {
    aws_cluster    = local.cluster_name
    aws_services   = [local.web_service_name, local.ops_service_name]
    aws_log_groups = [local.log_group_name]
    aws_queues     = var.queue_names
    aws_role_arn   = var.console_read_role_enabled ? local.console_read_role_arn : null
  }
}

output "db_dump_task_family" {
  description = "The developer dump task family; null when db_dump_enabled is off."
  value       = one(aws_ecs_task_definition.db_dump[*].family)
}

output "db_dump_bucket_name" {
  description = "The private bucket the dump task writes encrypted dumps to (objects expire after a day); null when db_dump_enabled is off."
  value       = one(aws_s3_bucket.db_dumps[*].bucket)
}
