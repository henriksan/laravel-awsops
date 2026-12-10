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

run "alarms_carry_the_console_prefix" {
  command = plan

  assert {
    condition     = length(aws_cloudwatch_metric_alarm.this) > 0 && alltrue([for a in aws_cloudwatch_metric_alarm.this : startswith(a.alarm_name, "shop-ops-")])
    error_message = "Every alarm is named with the console's prefix <name>-ops-."
  }

  assert {
    condition     = alltrue([for a in aws_cloudwatch_metric_alarm.this : a.treat_missing_data == "notBreaching"])
    error_message = "Missing data never breaches."
  }

  assert {
    condition     = alltrue([for a in aws_cloudwatch_metric_alarm.this : length(a.alarm_actions) == 0])
    error_message = "Alarms have no actions by default."
  }

  assert {
    condition = alltrue([for k in ["web-cpu-high", "ops-service-cpu-high", "web-tasks-at-max", "alb-target-5xx", "web-unhealthy-hosts"] :
    contains(keys(aws_cloudwatch_metric_alarm.this), k)])
    error_message = "The web, ops and load balancer alarms always exist."
  }
}

run "alarm_actions_applied" {
  command = plan

  variables {
    alarm_actions = ["arn:aws:sns:eu-west-1:123456789012:ops"]
  }

  assert {
    condition = alltrue([for a in aws_cloudwatch_metric_alarm.this :
      a.alarm_actions == toset(["arn:aws:sns:eu-west-1:123456789012:ops"]) &&
    a.ok_actions == toset(["arn:aws:sns:eu-west-1:123456789012:ops"])])
    error_message = "alarm_actions notify on alarm and on OK."
  }
}

run "aurora_capacity_tracks_mode" {
  command = plan

  assert {
    condition     = aws_cloudwatch_metric_alarm.this["aurora-capacity-high"].threshold == 3.6
    error_message = "minimal: capacity alarm at 90 % of 4 ACU."
  }

  assert {
    condition     = aws_cloudwatch_metric_alarm.this["aurora-cpu-high"].dimensions["DBClusterIdentifier"] == "shop"
    error_message = "The Aurora CPU alarm watches the app's cluster."
  }
}

run "aurora_capacity_tracks_production" {
  command = plan

  variables {
    infra_mode = "production"
  }

  assert {
    condition     = aws_cloudwatch_metric_alarm.this["aurora-capacity-high"].threshold == 57.6
    error_message = "production: capacity alarm at 90 % of 64 ACU."
  }
}

run "rds_alarms_without_aurora_capacity" {
  command = plan

  variables {
    database_type = "rds"
  }

  assert {
    condition = (
      contains(keys(aws_cloudwatch_metric_alarm.this), "db-cpu-high") &&
      contains(keys(aws_cloudwatch_metric_alarm.this), "db-free-storage-low") &&
      !contains(keys(aws_cloudwatch_metric_alarm.this), "aurora-capacity-high")
    )
    error_message = "RDS gets CPU and storage alarms, no Aurora capacity alarm."
  }

  assert {
    condition     = aws_cloudwatch_metric_alarm.this["db-free-storage-low"].threshold == 2147483648
    error_message = "Free storage alarm below 2 GiB."
  }
}

run "no_db_alarms_for_existing" {
  command = plan

  variables {
    database_type     = "existing"
    existing_database = { host = "db.example", name = "shop" }
  }

  assert {
    condition     = length([for k in keys(aws_cloudwatch_metric_alarm.this) : k if startswith(k, "aurora-") || startswith(k, "db-")]) == 0
    error_message = "No database alarm for a database the module does not manage."
  }
}

run "valkey_alarms_follow_groups" {
  command = plan

  assert {
    condition = (
      aws_cloudwatch_metric_alarm.this["cache-memory-warning"].threshold == 70 &&
      aws_cloudwatch_metric_alarm.this["cache-memory-critical"].threshold == 85 &&
      aws_cloudwatch_metric_alarm.this["cache-cpu-high"].dimensions["CacheClusterId"] == "shop-cache-001"
    )
    error_message = "The cache gets memory and CPU alarms on its primary node."
  }

  assert {
    condition     = length([for k in keys(aws_cloudwatch_metric_alarm.this) : k if startswith(k, "queue-")]) == 0
    error_message = "No queue alarms without the queue group."
  }
}

run "valkey_queue_alarms" {
  command = plan

  variables {
    valkey_queue_enabled = true
  }

  assert {
    condition     = aws_cloudwatch_metric_alarm.this["queue-memory-critical"].dimensions["CacheClusterId"] == "shop-queue-001"
    error_message = "The queue group gets its alarms on its primary node."
  }
}

run "no_cache_alarms_without_cache" {
  command = plan

  variables {
    valkey_cache_enabled = false
  }

  assert {
    condition     = length([for k in keys(aws_cloudwatch_metric_alarm.this) : k if startswith(k, "cache-")]) == 0
    error_message = "No cache alarms without the cache."
  }
}

run "tasks_at_max_tracks_the_bound" {
  command = plan

  assert {
    condition     = aws_cloudwatch_metric_alarm.this["web-tasks-at-max"].threshold == 2
    error_message = "minimal: tasks-at-max fires at 2 tasks."
  }
}

run "tasks_at_max_tracks_the_override" {
  command = plan

  variables {
    web_max_tasks = 7
  }

  assert {
    condition     = aws_cloudwatch_metric_alarm.this["web-tasks-at-max"].threshold == 7
    error_message = "tasks-at-max follows web_max_tasks."
  }
}

run "alarms_disabled" {
  command = plan

  variables {
    alarms_enabled = false
  }

  assert {
    condition     = length(aws_cloudwatch_metric_alarm.this) == 0
    error_message = "alarms_enabled = false creates no alarm."
  }
}

run "rejects_a_non_arn_action" {
  command = plan

  variables {
    alarm_actions = ["ops-topic"]
  }

  expect_failures = [var.alarm_actions]
}
