data "aws_caller_identity" "current" {}

data "aws_partition" "current" {}

data "aws_region" "current" {}

locals {
  account_id = data.aws_caller_identity.current.account_id
  partition  = data.aws_partition.current.partition
  region     = data.aws_region.current.region

  tags = merge(var.tags, { Project = var.name })

  # Keys starting with "_", "//" or "$" are comments, as the console reads them.
  infra_modes = {
    for k, v in jsondecode(file(coalesce(var.infra_modes_file, "${path.module}/infra-modes.json"))) :
    k => v if !startswith(k, "_") && !startswith(k, "//") && !startswith(k, "$")
  }
  mode = local.infra_modes[var.infra_mode]

  # Resolved sizes: an override variable wins over the mode (a 0 override is kept).
  web_cpu        = var.web_cpu != null ? var.web_cpu : local.mode.web_cpu
  web_memory     = var.web_memory != null ? var.web_memory : local.mode.web_memory
  web_min_tasks  = var.web_min_tasks != null ? var.web_min_tasks : local.mode.web_min_tasks
  web_max_tasks  = var.web_max_tasks != null ? var.web_max_tasks : local.mode.web_max_tasks
  ops_cpu        = var.ops_cpu != null ? var.ops_cpu : local.mode.ops_cpu
  ops_memory     = var.ops_memory != null ? var.ops_memory : local.mode.ops_memory
  aurora_min_acu = var.aurora_min_acu != null ? var.aurora_min_acu : local.mode.aurora_min_acu
  aurora_max_acu = var.aurora_max_acu != null ? var.aurora_max_acu : local.mode.aurora_max_acu

  # Mode-only values.
  aurora_reader         = local.mode.aurora_reader
  rds_instance_class    = local.mode.rds_instance_class
  rds_multi_az          = local.mode.rds_multi_az
  redis_node_type       = local.mode.redis_node_type
  redis_replicas        = local.mode.redis_replicas
  redis_queue_node_type = local.mode.redis_queue_node_type
  redis_queue_replicas  = local.mode.redis_queue_replicas

  # Names: every resource takes its name from here.
  cluster_name                 = var.name
  web_service_name             = "${var.name}-web"
  web_family                   = "${var.name}-web"
  ops_service_name             = "${var.name}-ops"
  ops_family                   = "${var.name}-ops"
  log_group_name               = "/ecs/${var.name}"
  container_insights_log_group = "/aws/ecs/containerinsights/${var.name}/performance"
  db_identifier                = var.name
  db_writer_identifier         = "${var.name}-writer"
  db_reader_identifier         = "${var.name}-reader"
  cache_group_id               = "${var.name}-cache"
  queue_group_id               = "${var.name}-queue"
  secret_name                  = "${var.name}/app"
  ecr_repository_name          = var.name
  execution_role_name          = "${var.name}-execution"
  web_task_role_name           = "${var.name}-web-task"
  ops_task_role_name           = "${var.name}-ops-task"
  deploy_role_name             = "${var.name}-github-deploy"
  console_read_role_name       = "${var.name}-console-read"
  alarm_prefix                 = "${var.name}-ops-"

  # ARNs built from names, so policy documents are known at plan time.
  role_arn_prefix        = "arn:${local.partition}:iam::${local.account_id}:role/"
  ecs_cluster_arn        = "arn:${local.partition}:ecs:${local.region}:${local.account_id}:cluster/${local.cluster_name}"
  log_group_arn          = "arn:${local.partition}:logs:${local.region}:${local.account_id}:log-group:${local.log_group_name}"
  container_insights_arn = "arn:${local.partition}:logs:${local.region}:${local.account_id}:log-group:${local.container_insights_log_group}"
}
