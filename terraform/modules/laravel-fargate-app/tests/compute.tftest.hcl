mock_provider "aws" {
  source = "./tests/mocks"
}

mock_provider "aws" {
  alias  = "us_west_2"
  source = "./tests/mocks"
}

variables {
  name            = "shop"
  domain_name     = "shop.example.com"
  route53_zone_id = "Z0123456789EXAMPLE"
}

# "Known" runs use an existing database without a secret, no Valkey, a given
# secret and a given image, so the container definitions are known at plan.

# One image, two roles

run "one_image_two_roles" {
  command = plan

  variables {
    database_type        = "existing"
    existing_database    = { host = "db.example", name = "shop" }
    secret_arn           = "arn:aws:secretsmanager:eu-west-1:123456789012:secret:shop/app-AbCdEf"
    valkey_cache_enabled = false
    image                = "public.ecr.aws/acme/shop:1"
  }

  assert {
    condition = (
      jsondecode(aws_ecs_task_definition.web.container_definitions)[0].image == "public.ecr.aws/acme/shop:1" &&
      jsondecode(aws_ecs_task_definition.ops.container_definitions)[0].image == "public.ecr.aws/acme/shop:1"
    )
    error_message = "Both roles run the same image."
  }

  assert {
    condition = (
      jsondecode(aws_ecs_task_definition.web.container_definitions)[0].name == "web" &&
      jsondecode(aws_ecs_task_definition.ops.container_definitions)[0].name == "ops"
    )
    error_message = "The containers are named web and ops."
  }

  assert {
    condition = (
      contains(jsondecode(aws_ecs_task_definition.web.container_definitions)[0].environment, { name = "CONTAINER_ROLE", value = "web" }) &&
      contains(jsondecode(aws_ecs_task_definition.ops.container_definitions)[0].environment, { name = "CONTAINER_ROLE", value = "ops" })
    )
    error_message = "CONTAINER_ROLE tells the image its role."
  }

  assert {
    condition = alltrue([
      for d in [aws_ecs_task_definition.web.container_definitions, aws_ecs_task_definition.ops.container_definitions] :
      contains(jsondecode(d)[0].secrets, { name = "APP_KEY", valueFrom = "arn:aws:secretsmanager:eu-west-1:123456789012:secret:shop/app-AbCdEf:APP_KEY::" })
    ])
    error_message = "Each secret key is injected from the app secret by key."
  }

  assert {
    condition = (
      jsondecode(aws_ecs_task_definition.web.container_definitions)[0].logConfiguration.options["awslogs-group"] == "/ecs/shop" &&
      jsondecode(aws_ecs_task_definition.ops.container_definitions)[0].logConfiguration.options["awslogs-group"] == "/ecs/shop" &&
      jsondecode(aws_ecs_task_definition.web.container_definitions)[0].logConfiguration.options["awslogs-stream-prefix"] == "web" &&
      jsondecode(aws_ecs_task_definition.ops.container_definitions)[0].logConfiguration.options["awslogs-stream-prefix"] == "ops"
    )
    error_message = "Both roles log to /ecs/shop with their role as stream prefix."
  }

  assert {
    condition = alltrue([
      for d in [aws_ecs_task_definition.web.container_definitions, aws_ecs_task_definition.ops.container_definitions] :
      jsondecode(d)[0].portMappings[0].containerPort == 8080 && jsondecode(d)[0].stopTimeout == 120
    ])
    error_message = "Containers listen on 8080 and get 120 s to stop."
  }
}

run "no_secret_in_plain_environment" {
  command = plan

  variables {
    database_type        = "existing"
    existing_database    = { host = "db.example", name = "shop" }
    secret_arn           = "arn:aws:secretsmanager:eu-west-1:123456789012:secret:shop/app-AbCdEf"
    valkey_cache_enabled = false
    image                = "public.ecr.aws/acme/shop:1"
    environment          = { FILESYSTEM_DISK = "s3" }
  }

  assert {
    condition = alltrue([
      for d in [aws_ecs_task_definition.web.container_definitions, aws_ecs_task_definition.ops.container_definitions] : alltrue([
        for e in jsondecode(d)[0].environment : !can(regex("(SECRET|PASSWORD|TOKEN|PRIVATE|CREDENTIAL)|(^|_)KEY$", e.name))
      ])
    ])
    error_message = "No plain environment entry looks secret."
  }

  assert {
    condition     = contains(jsondecode(aws_ecs_task_definition.web.container_definitions)[0].environment, { name = "FILESYSTEM_DISK", value = "s3" })
    error_message = "The caller's environment is passed through."
  }

  assert {
    condition     = contains(jsondecode(aws_ecs_task_definition.web.container_definitions)[0].environment, { name = "DB_HOST", value = "db.example" })
    error_message = "DB_HOST is the database host."
  }
}

# Task sizes

run "task_sizes_follow_mode_minimal" {
  command = plan

  assert {
    condition     = aws_ecs_task_definition.web.cpu == "512" && aws_ecs_task_definition.web.memory == "1024"
    error_message = "minimal web is 512/1024."
  }

  assert {
    condition     = aws_ecs_task_definition.ops.cpu == "512" && aws_ecs_task_definition.ops.memory == "2048"
    error_message = "minimal ops is 512/2048."
  }

  assert {
    condition = (
      one(aws_ecs_task_definition.web.runtime_platform).cpu_architecture == "X86_64" &&
      one(aws_ecs_task_definition.ops.runtime_platform).cpu_architecture == "X86_64"
    )
    error_message = "Tasks run on X86_64 by default."
  }
}

run "task_sizes_follow_mode_production" {
  command = plan

  variables {
    infra_mode = "production"
  }

  assert {
    condition     = aws_ecs_task_definition.web.cpu == "4096" && aws_ecs_task_definition.web.memory == "8192"
    error_message = "production web is 4096/8192."
  }

  assert {
    condition     = aws_ecs_task_definition.ops.cpu == "2048" && aws_ecs_task_definition.ops.memory == "4096"
    error_message = "production ops is 2048/4096."
  }
}

run "task_sizes_follow_overrides" {
  command = plan

  variables {
    web_cpu          = 1024
    web_memory       = 3072
    cpu_architecture = "ARM64"
  }

  assert {
    condition     = aws_ecs_task_definition.web.cpu == "1024" && aws_ecs_task_definition.web.memory == "3072"
    error_message = "Overrides win over the mode."
  }

  assert {
    condition = (
      one(aws_ecs_task_definition.web.runtime_platform).cpu_architecture == "ARM64" &&
      one(aws_ecs_task_definition.ops.runtime_platform).cpu_architecture == "ARM64"
    )
    error_message = "cpu_architecture ARM64 reaches both task definitions."
  }
}

# Ops: one task, stop before start

run "ops_never_runs_two" {
  command = plan

  assert {
    condition = (
      aws_ecs_service.ops.desired_count == 1 &&
      aws_ecs_service.ops.deployment_minimum_healthy_percent == 0 &&
      aws_ecs_service.ops.deployment_maximum_percent == 100
    )
    error_message = "Ops runs one task and stops it before starting the next."
  }

  assert {
    condition     = length(aws_ecs_service.ops.load_balancer) == 0 && length(aws_lb_target_group.ops) == 0 && length(aws_lb_listener_rule.ops) == 0
    error_message = "Without ops_domain_name ops is not behind the load balancer."
  }
}

run "ops_behind_its_hostname" {
  command = plan

  variables {
    ops_domain_name = "ops.shop.example.com"
  }

  assert {
    condition     = length(aws_ecs_service.ops.load_balancer) == 1 && one(aws_ecs_service.ops.load_balancer).container_name == "ops"
    error_message = "With ops_domain_name the ops container is behind the load balancer."
  }

  assert {
    condition     = one(one(aws_lb_listener_rule.ops[0].condition).host_header).values == toset(["ops.shop.example.com"])
    error_message = "The ops rule matches only the ops hostname."
  }

  assert {
    condition     = aws_ecs_service.ops.desired_count == 1 && aws_ecs_service.ops.deployment_maximum_percent == 100
    error_message = "Ops still runs one task."
  }
}

# Web

run "web_service_private_with_rollback" {
  command = plan

  assert {
    condition = (
      one(aws_ecs_service.web.network_configuration).assign_public_ip == false &&
      one(aws_ecs_service.ops.network_configuration).assign_public_ip == false
    )
    error_message = "No task gets a public IP."
  }

  assert {
    condition = (
      one(aws_ecs_service.web.deployment_circuit_breaker).enable == true &&
      one(aws_ecs_service.web.deployment_circuit_breaker).rollback == true
    )
    error_message = "A failing web deploy rolls back."
  }

  assert {
    condition     = aws_ecs_service.web.enable_execute_command == true
    error_message = "ECS Exec is on."
  }

  assert {
    condition     = aws_ecs_service.web.desired_count == 1
    error_message = "Web starts at the mode's minimum."
  }
}

run "autoscaling_bounds_minimal" {
  command = plan

  assert {
    condition     = aws_appautoscaling_target.web.min_capacity == 1 && aws_appautoscaling_target.web.max_capacity == 2
    error_message = "minimal scales web 1..2."
  }

  assert {
    condition     = aws_appautoscaling_target.web.resource_id == "service/shop/shop-web"
    error_message = "The scaling target is the web service."
  }

  assert {
    condition     = one(aws_appautoscaling_policy.web_cpu.target_tracking_scaling_policy_configuration).target_value == 50
    error_message = "CPU target defaults to 50."
  }

  assert {
    condition = (
      one(aws_appautoscaling_policy.web_requests.target_tracking_scaling_policy_configuration).target_value == 300 &&
      one(one(aws_appautoscaling_policy.web_requests.target_tracking_scaling_policy_configuration).predefined_metric_specification).predefined_metric_type == "ALBRequestCountPerTarget"
    )
    error_message = "Requests target defaults to 300 per task."
  }
}

run "autoscaling_bounds_override" {
  command = plan

  variables {
    web_max_tasks = 5
  }

  assert {
    condition     = aws_appautoscaling_target.web.max_capacity == 5
    error_message = "web_max_tasks overrides the mode."
  }
}

run "autoscaling_bounds_max" {
  command = plan

  variables {
    infra_mode = "max"
  }

  assert {
    condition     = aws_appautoscaling_target.web.min_capacity == 4 && aws_appautoscaling_target.web.max_capacity == 40
    error_message = "max scales web 4..40."
  }
}

# Plain environment refuses secrets

run "rejects_environment_secret" {
  command = plan

  variables {
    environment = { STRIPE_SECRET = "x" }
  }

  expect_failures = [var.environment]
}

run "rejects_environment_password" {
  command = plan

  variables {
    environment = { MAIL_PASSWORD = "x" }
  }

  expect_failures = [var.environment]
}

run "rejects_environment_container_role" {
  command = plan

  variables {
    environment = { CONTAINER_ROLE = "x" }
  }

  expect_failures = [var.environment]
}

run "rejects_environment_secret_key" {
  command = plan

  variables {
    environment = { APP_KEY = "x" }
  }

  expect_failures = [var.environment]
}

run "rejects_environment_lowercase" {
  command = plan

  variables {
    environment = { lower = "x" }
  }

  expect_failures = [var.environment]
}

# Edge

run "tls_only_edge" {
  command = plan

  assert {
    condition = (
      aws_lb_listener.https.ssl_policy == "ELBSecurityPolicy-TLS13-1-2-2021-06" &&
      aws_lb_listener.https.port == 443 &&
      aws_lb_listener.https.protocol == "HTTPS"
    )
    error_message = "HTTPS listens on 443 with the TLS 1.3 policy."
  }

  assert {
    condition = (
      one(aws_lb_listener.http.default_action).type == "redirect" &&
      one(one(aws_lb_listener.http.default_action).redirect).status_code == "HTTP_301" &&
      one(one(aws_lb_listener.http.default_action).redirect).protocol == "HTTPS"
    )
    error_message = "HTTP only redirects to HTTPS."
  }

  assert {
    condition     = aws_lb.this.internal == false && aws_lb.this.drop_invalid_header_fields == true && aws_lb.this.idle_timeout == 120
    error_message = "The ALB is public, drops invalid headers and idles 120 s."
  }

  assert {
    condition     = aws_lb_target_group.web.target_type == "ip" && one(aws_lb_target_group.web.health_check).path == "/up"
    error_message = "The web target group checks /up on IP targets."
  }
}

run "certificate_created_and_validated" {
  command = plan

  variables {
    ops_domain_name = "ops.shop.example.com"
  }

  assert {
    condition     = length(aws_acm_certificate.this) == 1 && aws_acm_certificate.this[0].domain_name == "shop.example.com"
    error_message = "One certificate for the app's hostname."
  }

  assert {
    condition     = aws_acm_certificate.this[0].subject_alternative_names == toset(["ops.shop.example.com"])
    error_message = "The ops hostname is a SAN."
  }

  assert {
    condition     = keys(aws_route53_record.certificate_validation) == ["ops.shop.example.com", "shop.example.com"]
    error_message = "One validation record per hostname."
  }

  assert {
    condition     = length(aws_acm_certificate_validation.this) == 1
    error_message = "The certificate is validated."
  }

  assert {
    condition     = keys(aws_route53_record.alias) == ["ops.shop.example.com", "shop.example.com"]
    error_message = "Both hostnames get an alias."
  }
}

run "existing_certificate_used" {
  command = plan

  variables {
    certificate_arn = "arn:aws:acm:eu-west-1:123456789012:certificate/0123abcd-0123-0123-0123-0123456789ab"
    route53_zone_id = null
  }

  assert {
    condition = (
      length(aws_acm_certificate.this) == 0 &&
      length(aws_route53_record.certificate_validation) == 0 &&
      length(aws_acm_certificate_validation.this) == 0 &&
      length(aws_route53_record.alias) == 0
    )
    error_message = "A given certificate without a zone creates no certificate, validation or alias."
  }

  assert {
    condition     = aws_lb_listener.https.certificate_arn == "arn:aws:acm:eu-west-1:123456789012:certificate/0123abcd-0123-0123-0123-0123456789ab"
    error_message = "The HTTPS listener uses the given certificate."
  }
}

run "accelerator_off_by_default" {
  command = plan

  assert {
    condition     = length(aws_globalaccelerator_accelerator.this) == 0 && length(aws_globalaccelerator_listener.this) == 0 && length(aws_globalaccelerator_endpoint_group.this) == 0
    error_message = "No accelerator by default."
  }

  assert {
    condition     = output.global_accelerator_ips == []
    error_message = "No accelerator IPs by default."
  }
}

run "accelerator_optional" {
  command = plan

  variables {
    global_accelerator_enabled = true
  }

  assert {
    condition     = length(aws_globalaccelerator_accelerator.this) == 1
    error_message = "One accelerator when enabled."
  }

  assert {
    condition     = toset([for p in aws_globalaccelerator_listener.this[0].port_range : p.from_port]) == toset([80, 443])
    error_message = "The accelerator listens on 80 and 443."
  }

  assert {
    condition = (
      aws_globalaccelerator_endpoint_group.this[0].endpoint_group_region == "eu-west-1" &&
      one(aws_globalaccelerator_endpoint_group.this[0].endpoint_configuration).client_ip_preservation_enabled == true
    )
    error_message = "The endpoint group is the ALB's region and preserves client IPs."
  }
}

# ECR, cluster, logs

run "ecr_scans_and_keeps_thirty" {
  command = plan

  assert {
    condition     = one(aws_ecr_repository.this.image_scanning_configuration).scan_on_push == true
    error_message = "Images are scanned on push."
  }

  assert {
    condition     = one(aws_ecr_repository.this.encryption_configuration).encryption_type == "AES256"
    error_message = "The repository is encrypted."
  }

  assert {
    condition     = jsondecode(aws_ecr_lifecycle_policy.this.policy).rules[0].selection.countNumber == 30
    error_message = "The newest 30 images are kept."
  }
}

run "cluster_and_logs" {
  command = plan

  assert {
    condition     = one([for s in aws_ecs_cluster.this.setting : s.value if s.name == "containerInsights"]) == "enabled"
    error_message = "Container Insights is on."
  }

  assert {
    condition     = aws_cloudwatch_log_group.app.name == "/ecs/shop" && aws_cloudwatch_log_group.app.retention_in_days == 90
    error_message = "Logs go to /ecs/shop for 90 days."
  }
}

run "log_retention_configurable" {
  command = plan

  variables {
    log_retention_days = 30
  }

  assert {
    condition     = aws_cloudwatch_log_group.app.retention_in_days == 30
    error_message = "log_retention_days sets the retention."
  }
}

run "rejects_log_retention_outside_cloudwatch_values" {
  command = plan

  variables {
    log_retention_days = 42
  }

  expect_failures = [var.log_retention_days]
}
