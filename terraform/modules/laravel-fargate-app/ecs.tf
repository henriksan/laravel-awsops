# Compute: one ECR repository, one ECS cluster, and two services from one
# image. CONTAINER_ROLE tells the image which role it plays: "web" serves
# HTTP behind the load balancer and autoscales; "ops" runs the queue workers
# and the scheduler as exactly one task (stop before start: never two
# schedulers). Tasks run in the app subnets without public IPs and egress
# through the one NAT gateway. Secrets are injected per key from Secrets
# Manager; plain environment holds no secret (task definitions are readable).

resource "aws_ecr_repository" "this" {
  name         = local.ecr_repository_name
  force_delete = false

  image_scanning_configuration {
    scan_on_push = true
  }

  encryption_configuration {
    encryption_type = "AES256"
  }

  tags = local.tags
}

resource "aws_ecr_lifecycle_policy" "this" {
  repository = aws_ecr_repository.this.name

  policy = jsonencode({
    rules = [
      {
        rulePriority = 1
        description  = "Keep the newest 30 images"
        selection = {
          tagStatus   = "any"
          countType   = "imageCountMoreThan"
          countNumber = 30
        }
        action = {
          type = "expire"
        }
      },
    ]
  })
}

resource "aws_cloudwatch_log_group" "app" {
  name              = local.log_group_name
  retention_in_days = var.log_retention_days

  tags = local.tags
}

resource "aws_ecs_cluster" "this" {
  name = local.cluster_name

  setting {
    name  = "containerInsights"
    value = "enabled"
  }

  tags = local.tags
}

resource "aws_ecs_cluster_capacity_providers" "this" {
  cluster_name       = aws_ecs_cluster.this.name
  capacity_providers = ["FARGATE", "FARGATE_SPOT"]

  default_capacity_provider_strategy {
    capacity_provider = "FARGATE"
    base              = 1
    weight            = 1
  }
}

locals {
  image = var.image != null ? var.image : "${aws_ecr_repository.this.repository_url}:latest"

  # Connection settings the module knows; none of them is secret.
  connection_environment = merge(
    {
      DB_CONNECTION = "pgsql"
      DB_HOST       = local.database_host
      DB_PORT       = tostring(local.database_port)
      DB_DATABASE   = local.database_name_effective
      DB_SSLMODE    = "require"
    },
    var.valkey_cache_enabled ? {
      REDIS_HOST   = aws_elasticache_replication_group.cache[0].primary_endpoint_address
      REDIS_PORT   = "6379"
      REDIS_SCHEME = "tls"
    } : {},
    var.valkey_queue_enabled ? {
      REDIS_QUEUE_HOST = aws_elasticache_replication_group.queue[0].primary_endpoint_address
    } : {},
  )

  app_environment = merge(local.connection_environment, var.environment)

  # Whether a database secret exists, decided from inputs so it is known at plan.
  database_secret_injected = local.managed_database || try(var.existing_database.secret_arn, null) != null

  # Each key of the app secret becomes the env var of the same name.
  container_secrets = concat(
    [for k in var.secret_keys : { name = k, valueFrom = "${local.app_secret_arn}:${k}::" }],
    local.database_secret_injected ? [
      { name = "DB_USERNAME", valueFrom = "${local.database_secret_arn}:username::" },
      { name = "DB_PASSWORD", valueFrom = "${local.database_secret_arn}:password::" },
    ] : [],
  )

  container_definitions = {
    for role in ["web", "ops"] : role => jsonencode([
      {
        name      = role
        image     = local.image
        essential = true
        portMappings = [
          { containerPort = var.container_port, protocol = "tcp" },
        ]
        environment = [
          for k, v in merge(local.app_environment, { CONTAINER_ROLE = role }) : { name = k, value = v }
        ]
        secrets     = local.container_secrets
        stopTimeout = 120
        linuxParameters = {
          initProcessEnabled = true
        }
        logConfiguration = {
          logDriver = "awslogs"
          options = {
            awslogs-group         = local.log_group_name
            awslogs-region        = local.region
            awslogs-stream-prefix = role
          }
        }
      },
    ])
  }
}

resource "aws_ecs_task_definition" "web" {
  family                   = local.web_family
  requires_compatibilities = ["FARGATE"]
  network_mode             = "awsvpc"
  cpu                      = tostring(local.web_cpu)
  memory                   = tostring(local.web_memory)
  execution_role_arn       = aws_iam_role.execution.arn
  task_role_arn            = aws_iam_role.web_task.arn
  container_definitions    = local.container_definitions["web"]

  runtime_platform {
    operating_system_family = "LINUX"
    cpu_architecture        = var.cpu_architecture
  }

  tags = local.tags
}

resource "aws_ecs_task_definition" "ops" {
  family                   = local.ops_family
  requires_compatibilities = ["FARGATE"]
  network_mode             = "awsvpc"
  cpu                      = tostring(local.ops_cpu)
  memory                   = tostring(local.ops_memory)
  execution_role_arn       = aws_iam_role.execution.arn
  task_role_arn            = aws_iam_role.ops_task.arn
  container_definitions    = local.container_definitions["ops"]

  runtime_platform {
    operating_system_family = "LINUX"
    cpu_architecture        = var.cpu_architecture
  }

  tags = local.tags
}

resource "aws_ecs_service" "web" {
  name            = local.web_service_name
  cluster         = aws_ecs_cluster.this.id
  task_definition = aws_ecs_task_definition.web.arn
  desired_count   = local.web_min_tasks

  capacity_provider_strategy {
    capacity_provider = "FARGATE"
    base              = 1
    weight            = 1
  }

  network_configuration {
    subnets          = local.app_subnet_ids
    security_groups  = [aws_security_group.app.id]
    assign_public_ip = false
  }

  load_balancer {
    target_group_arn = aws_lb_target_group.web.arn
    container_name   = "web"
    container_port   = var.container_port
  }

  deployment_circuit_breaker {
    enable   = true
    rollback = true
  }

  deployment_minimum_healthy_percent = 100
  deployment_maximum_percent         = 200

  enable_execute_command            = true
  health_check_grace_period_seconds = 60
  propagate_tags                    = "SERVICE"

  tags = local.tags

  # Deploys register new task definitions; autoscaling owns the count.
  lifecycle {
    ignore_changes = [task_definition, desired_count]
  }

  depends_on = [aws_lb_listener.https, aws_ecs_cluster_capacity_providers.this]
}

resource "aws_ecs_service" "ops" {
  name            = local.ops_service_name
  cluster         = aws_ecs_cluster.this.id
  task_definition = aws_ecs_task_definition.ops.arn
  desired_count   = 1

  capacity_provider_strategy {
    capacity_provider = "FARGATE"
    base              = 1
    weight            = 1
  }

  network_configuration {
    subnets          = local.app_subnet_ids
    security_groups  = [aws_security_group.app.id]
    assign_public_ip = false
  }

  dynamic "load_balancer" {
    for_each = var.ops_domain_name != null ? [1] : []

    content {
      target_group_arn = aws_lb_target_group.ops[0].arn
      container_name   = "ops"
      container_port   = var.container_port
    }
  }

  deployment_circuit_breaker {
    enable   = true
    rollback = true
  }

  # Stop before start: never two schedulers.
  deployment_minimum_healthy_percent = 0
  deployment_maximum_percent         = 100

  enable_execute_command            = true
  health_check_grace_period_seconds = var.ops_domain_name != null ? 60 : null
  propagate_tags                    = "SERVICE"

  tags = local.tags

  lifecycle {
    ignore_changes = [task_definition]
  }

  depends_on = [aws_lb_listener.https, aws_lb_listener_rule.ops, aws_ecs_cluster_capacity_providers.this]
}

# Web autoscaling within the mode's bounds.

resource "aws_appautoscaling_target" "web" {
  service_namespace  = "ecs"
  scalable_dimension = "ecs:service:DesiredCount"
  resource_id        = "service/${local.cluster_name}/${local.web_service_name}"
  min_capacity       = local.web_min_tasks
  max_capacity       = local.web_max_tasks

  tags = local.tags

  lifecycle {
    precondition {
      condition     = local.web_min_tasks <= local.web_max_tasks
      error_message = "web_min_tasks exceeds web_max_tasks."
    }
  }

  depends_on = [aws_ecs_service.web]
}

resource "aws_appautoscaling_policy" "web_cpu" {
  name               = "${local.web_service_name}-cpu"
  policy_type        = "TargetTrackingScaling"
  service_namespace  = aws_appautoscaling_target.web.service_namespace
  scalable_dimension = aws_appautoscaling_target.web.scalable_dimension
  resource_id        = aws_appautoscaling_target.web.resource_id

  target_tracking_scaling_policy_configuration {
    target_value = var.autoscaling_cpu_target

    predefined_metric_specification {
      predefined_metric_type = "ECSServiceAverageCPUUtilization"
    }
  }
}

resource "aws_appautoscaling_policy" "web_requests" {
  name               = "${local.web_service_name}-requests"
  policy_type        = "TargetTrackingScaling"
  service_namespace  = aws_appautoscaling_target.web.service_namespace
  scalable_dimension = aws_appautoscaling_target.web.scalable_dimension
  resource_id        = aws_appautoscaling_target.web.resource_id

  target_tracking_scaling_policy_configuration {
    target_value = var.autoscaling_requests_per_target

    predefined_metric_specification {
      predefined_metric_type = "ALBRequestCountPerTarget"
      resource_label         = "${aws_lb.this.arn_suffix}/${aws_lb_target_group.web.arn_suffix}"
    }
  }
}
