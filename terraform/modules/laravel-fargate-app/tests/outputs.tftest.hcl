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

run "maps_onto_ops_aws_apps" {
  command = plan

  assert {
    condition = sort(keys(output.ops_aws_app)) == tolist([
      "alarm_prefixes", "aurora_cluster", "cluster", "cost_filters", "node_health", "queues",
      "redis_groups", "role_arn", "secrets", "self_service", "services",
    ])
    error_message = "ops_aws_app carries exactly the ops.aws.apps keys."
  }

  assert {
    condition     = output.ops_aws_app.cluster == "shop"
    error_message = "cluster is the ECS cluster."
  }

  assert {
    condition     = output.ops_aws_app.services.web == { label = "Web", service = "shop-web", container = "web", log_group = "/ecs/shop", stream_prefix = "web/" }
    error_message = "services.web maps the web service."
  }

  assert {
    condition     = output.ops_aws_app.services.ops.service == "shop-ops" && output.ops_aws_app.services.ops.container == "ops"
    error_message = "services.ops maps the ops service."
  }

  assert {
    condition     = output.ops_aws_app.self_service == "ops" && contains(keys(output.ops_aws_app.services), output.ops_aws_app.self_service)
    error_message = "self_service is ops, a key of services."
  }

  assert {
    condition     = output.ops_aws_app.node_health.log_group == "/aws/ecs/containerinsights/shop/performance"
    error_message = "node_health reads the Container Insights log group."
  }

  assert {
    condition     = output.ops_aws_app.alarm_prefixes == ["shop-ops-"]
    error_message = "alarm_prefixes lists the alarms' prefix."
  }

  assert {
    condition     = output.ops_aws_app.cost_filters.tags.Project == ["shop"]
    error_message = "Costs filter on the Project tag."
  }

  assert {
    condition = (
      output.ops_aws_app.secrets.app.secret == "shop/app" &&
      output.ops_aws_app.secrets.app.restart_service == "web" &&
      contains(keys(output.ops_aws_app.services), output.ops_aws_app.secrets.app.restart_service)
    )
    error_message = "secrets.app names the app secret and restarts web, a key of services."
  }

  assert {
    condition     = output.ops_aws_app.aurora_cluster == "shop"
    error_message = "aurora_cluster is the app's cluster."
  }

  assert {
    condition     = output.ops_aws_app.redis_groups.cache.replication_group == "shop-cache"
    error_message = "redis_groups.cache maps the cache group."
  }

  assert {
    condition     = output.ops_aws_app.queues.default.redis_connection == "default" && output.ops_aws_app.queues.default.queues == tolist(["default"])
    error_message = "Queues run on the default connection without a queue group."
  }
}

run "role_arn_follows_the_read_role" {
  command = plan

  assert {
    condition     = output.ops_aws_app.role_arn == "arn:aws:iam::123456789012:role/shop-console-read"
    error_message = "role_arn is the console read role."
  }
}

run "role_arn_null_without_the_read_role" {
  command = plan

  variables {
    console_read_role_enabled = false
  }

  assert {
    condition     = output.ops_aws_app.role_arn == null && output.ops_registry.aws_role_arn == null
    error_message = "No role_arn without the console read role."
  }
}

run "variants_map_correctly_rds" {
  command = plan

  variables {
    database_type = "rds"
  }

  assert {
    condition     = output.ops_aws_app.aurora_cluster == null
    error_message = "No aurora_cluster with RDS."
  }
}

run "variants_map_correctly_existing_aurora" {
  command = plan

  variables {
    database_type     = "existing"
    existing_database = { host = "db.example", name = "shop", aurora_cluster_identifier = "legacy-aurora" }
  }

  assert {
    condition     = output.ops_aws_app.aurora_cluster == "legacy-aurora"
    error_message = "An existing Aurora cluster is mapped by its identifier."
  }
}

run "variants_map_correctly_queue_group" {
  command = plan

  variables {
    valkey_queue_enabled = true
  }

  assert {
    condition = (
      output.ops_aws_app.redis_groups.queue.replication_group == "shop-queue" &&
      output.ops_aws_app.queues.default.redis_connection == "queue"
    )
    error_message = "The queue group is mapped and queues run on the queue connection."
  }
}

run "variants_map_correctly_no_valkey" {
  command = plan

  variables {
    valkey_cache_enabled = false
    valkey_queue_enabled = false
  }

  assert {
    condition     = length(output.ops_aws_app.redis_groups) == 0 && length(output.ops_aws_app.queues) == 0
    error_message = "Without Valkey there are no redis groups and no queues."
  }
}

run "variants_map_correctly_given_secret" {
  command = plan

  variables {
    secret_arn = "arn:aws:secretsmanager:eu-west-1:123456789012:secret:shop/app-AbCdEf"
  }

  assert {
    condition     = output.ops_aws_app.secrets.app.secret == "arn:aws:secretsmanager:eu-west-1:123456789012:secret:shop/app-AbCdEf"
    error_message = "A referenced secret is mapped by its ARN."
  }
}

run "registry_row_satisfies_the_console_patterns" {
  command = plan

  assert {
    condition     = can(regex("^[A-Za-z0-9_-]{1,255}$", output.ops_registry.aws_cluster))
    error_message = "aws_cluster matches the registry pattern."
  }

  assert {
    condition     = length(output.ops_registry.aws_services) <= 20 && alltrue([for s in output.ops_registry.aws_services : can(regex("^[A-Za-z0-9_-]{1,255}$", s))])
    error_message = "aws_services match the registry pattern."
  }

  assert {
    condition     = length(output.ops_registry.aws_log_groups) <= 20 && alltrue([for g in output.ops_registry.aws_log_groups : can(regex("^[A-Za-z0-9_\\-\\/.#]{1,512}$", g))])
    error_message = "aws_log_groups match the registry pattern."
  }

  assert {
    condition     = length(output.ops_registry.aws_queues) <= 20 && alltrue([for q in output.ops_registry.aws_queues : can(regex("^[A-Za-z0-9_:.\\-]{1,255}$", q))])
    error_message = "aws_queues match the registry pattern."
  }

  assert {
    condition     = can(regex("^arn:aws(-[a-z]+)*:iam::[0-9]{12}:role/[A-Za-z0-9+=,.@_/-]{1,512}$", output.ops_registry.aws_role_arn))
    error_message = "aws_role_arn is an IAM role ARN."
  }
}

run "rejects_bad_queue_names" {
  command = plan

  variables {
    queue_names = ["bad queue"]
  }

  expect_failures = [var.queue_names]
}

run "urls" {
  command = plan

  assert {
    condition     = output.web_url == "https://shop.example.com" && output.ops_url == null
    error_message = "web_url is the app's hostname; no ops_url without ops_domain_name."
  }
}

run "urls_with_ops_domain" {
  command = plan

  variables {
    ops_domain_name = "ops.shop.example.com"
  }

  assert {
    condition     = output.ops_url == "https://ops.shop.example.com"
    error_message = "ops_url follows ops_domain_name."
  }
}
