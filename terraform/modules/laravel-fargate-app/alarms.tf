# CloudWatch alarms named <name>-ops-<key>: the prefix the ops console lists
# (ops_aws_app alarm_prefixes). Sized to the mode and created only for
# resources that exist. Actions are optional (alarm_actions).

locals {
  ecs_service_dimensions = {
    web = { ClusterName = local.cluster_name, ServiceName = local.web_service_name }
    ops = { ClusterName = local.cluster_name, ServiceName = local.ops_service_name }
  }

  base_alarms = {
    web-cpu-high = {
      description = "Web CPU above 80 %."
      namespace   = "AWS/ECS"
      metric      = "CPUUtilization"
      statistic   = "Average"
      period      = 300
      periods     = 2
      comparison  = "GreaterThanThreshold"
      threshold   = 80
      dimensions  = tomap(local.ecs_service_dimensions.web)
    }
    ops-service-cpu-high = {
      description = "Ops CPU above 80 %."
      namespace   = "AWS/ECS"
      metric      = "CPUUtilization"
      statistic   = "Average"
      period      = 300
      periods     = 2
      comparison  = "GreaterThanThreshold"
      threshold   = 80
      dimensions  = tomap(local.ecs_service_dimensions.ops)
    }
    web-tasks-at-max = {
      description = "Web runs at its maximum task count: autoscaling has no room left."
      namespace   = "ECS/ContainerInsights"
      metric      = "RunningTaskCount"
      statistic   = "Average"
      period      = 300
      periods     = 3
      comparison  = "GreaterThanOrEqualToThreshold"
      threshold   = local.web_max_tasks
      dimensions  = tomap(local.ecs_service_dimensions.web)
    }
    alb-target-5xx = {
      description = "At least 50 target 5xx responses per minute."
      namespace   = "AWS/ApplicationELB"
      metric      = "HTTPCode_Target_5XX_Count"
      statistic   = "Sum"
      period      = 60
      periods     = 3
      comparison  = "GreaterThanOrEqualToThreshold"
      threshold   = 50
      dimensions  = tomap({ LoadBalancer = aws_lb.this.arn_suffix })
    }
    web-unhealthy-hosts = {
      description = "Web has unhealthy targets."
      namespace   = "AWS/ApplicationELB"
      metric      = "UnHealthyHostCount"
      statistic   = "Maximum"
      period      = 60
      periods     = 3
      comparison  = "GreaterThanThreshold"
      threshold   = 0
      dimensions  = tomap({ LoadBalancer = aws_lb.this.arn_suffix, TargetGroup = aws_lb_target_group.web.arn_suffix })
    }
  }

  aurora_alarms = { for k, v in {
    aurora-cpu-high = {
      description = "Aurora CPU above 80 %."
      namespace   = "AWS/RDS"
      metric      = "CPUUtilization"
      statistic   = "Average"
      period      = 300
      periods     = 2
      comparison  = "GreaterThanThreshold"
      threshold   = 80
      dimensions  = tomap({ DBClusterIdentifier = local.db_identifier })
    }
    aurora-capacity-high = {
      description = "Aurora capacity at 90 % of its maximum ACU."
      namespace   = "AWS/RDS"
      metric      = "ServerlessDatabaseCapacity"
      statistic   = "Average"
      period      = 300
      periods     = 2
      comparison  = "GreaterThanOrEqualToThreshold"
      threshold   = 0.9 * local.aurora_max_acu
      dimensions  = tomap({ DBClusterIdentifier = local.db_identifier })
    }
  } : k => v if local.aurora }

  rds_alarms = { for k, v in {
    db-cpu-high = {
      description = "Database CPU above 80 %."
      namespace   = "AWS/RDS"
      metric      = "CPUUtilization"
      statistic   = "Average"
      period      = 300
      periods     = 2
      comparison  = "GreaterThanThreshold"
      threshold   = 80
      dimensions  = tomap({ DBInstanceIdentifier = local.db_identifier })
    }
    db-free-storage-low = {
      description = "Database free storage below 2 GiB."
      namespace   = "AWS/RDS"
      metric      = "FreeStorageSpace"
      statistic   = "Minimum"
      period      = 300
      periods     = 1
      comparison  = "LessThanThreshold"
      threshold   = 2 * 1024 * 1024 * 1024
      dimensions  = tomap({ DBInstanceIdentifier = local.db_identifier })
    }
  } : k => v if local.rds }

  # The primary node of each enabled Valkey group.
  valkey_alarm_groups = merge(
    var.valkey_cache_enabled ? { cache = local.cache_group_id } : {},
    var.valkey_queue_enabled ? { queue = local.queue_group_id } : {},
  )

  valkey_alarms = merge([
    for group, id in local.valkey_alarm_groups : {
      "${group}-memory-warning" = {
        description = "Valkey ${group} memory above 70 %."
        namespace   = "AWS/ElastiCache"
        metric      = "DatabaseMemoryUsagePercentage"
        statistic   = "Average"
        period      = 300
        periods     = 2
        comparison  = "GreaterThanThreshold"
        threshold   = 70
        dimensions  = tomap({ CacheClusterId = "${id}-001" })
      }
      "${group}-memory-critical" = {
        description = "Valkey ${group} memory above 85 %."
        namespace   = "AWS/ElastiCache"
        metric      = "DatabaseMemoryUsagePercentage"
        statistic   = "Average"
        period      = 300
        periods     = 2
        comparison  = "GreaterThanThreshold"
        threshold   = 85
        dimensions  = tomap({ CacheClusterId = "${id}-001" })
      }
      "${group}-cpu-high" = {
        description = "Valkey ${group} engine CPU above 80 %."
        namespace   = "AWS/ElastiCache"
        metric      = "EngineCPUUtilization"
        statistic   = "Average"
        period      = 300
        periods     = 2
        comparison  = "GreaterThanThreshold"
        threshold   = 80
        dimensions  = tomap({ CacheClusterId = "${id}-001" })
      }
    }
  ]...)

  alarms = merge(local.base_alarms, local.aurora_alarms, local.rds_alarms, local.valkey_alarms)
}

resource "aws_cloudwatch_metric_alarm" "this" {
  for_each = { for k, v in local.alarms : k => v if var.alarms_enabled }

  alarm_name          = "${local.alarm_prefix}${each.key}"
  alarm_description   = each.value.description
  namespace           = each.value.namespace
  metric_name         = each.value.metric
  statistic           = each.value.statistic
  period              = each.value.period
  evaluation_periods  = each.value.periods
  comparison_operator = each.value.comparison
  threshold           = each.value.threshold
  dimensions          = each.value.dimensions
  treat_missing_data  = "notBreaching"
  alarm_actions       = var.alarm_actions
  ok_actions          = var.alarm_actions

  tags = local.tags
}
