# The ops console's read role (<name>-console-read): exactly the read layer's
# operations (AwsAppClients::ReadOperations). ECS, log-query starts, the database
# and Valkey groups are scoped to this app; metrics, alarms, cost, scaling reads
# and GetQueryResults/StopQuery are account-wide (Resource "*").
#
# Never granted here: ecs:DescribeTaskDefinition (it returns env values),
# Secrets Manager, SSM parameters, KMS, iam:PassRole, and any write.
# Only console matters live in this file; every statement lists its actions as
# Action = [ ... ] so the pest guard can compare them with ReadOperations.

locals {
  # Added to the ops task role: the console in this app assumes the read role.
  console_read_assume_statement = {
    Sid      = "AssumeConsoleRead"
    Effect   = "Allow"
    Action   = ["sts:AssumeRole"]
    Resource = [local.console_read_role_arn]
  }

  console_read_statements = concat(
    [
      {
        Sid       = "EcsRead"
        Effect    = "Allow"
        Action    = ["ecs:DescribeServices", "ecs:ListTasks", "ecs:DescribeTasks"]
        Resource  = ["*"]
        Condition = { ArnEquals = { "ecs:cluster" = local.ecs_cluster_arn } }
      },
      {
        Sid      = "ScalingRead"
        Effect   = "Allow"
        Action   = ["application-autoscaling:DescribeScalableTargets", "application-autoscaling:DescribeScalingPolicies", "application-autoscaling:DescribeScalingActivities"]
        Resource = ["*"]
      },
      {
        Sid      = "LogsRead"
        Effect   = "Allow"
        Action   = ["logs:StartQuery", "logs:FilterLogEvents"]
        Resource = ["${local.log_group_arn}:*", "${local.container_insights_arn}:*"]
      },
      {
        Sid      = "LogsQueryResults"
        Effect   = "Allow"
        Action   = ["logs:GetQueryResults", "logs:StopQuery"]
        Resource = ["*"]
      },
      {
        Sid      = "Metrics"
        Effect   = "Allow"
        Action   = ["cloudwatch:GetMetricData", "cloudwatch:DescribeAlarms", "cloudwatch:DescribeAlarmHistory"]
        Resource = ["*"]
      },
      {
        Sid      = "CostRead"
        Effect   = "Allow"
        Action   = ["ce:GetCostAndUsage", "ce:GetCostForecast"]
        Resource = ["*"]
      },
    ],
    length(local.database_arns) == 0 ? [] : [
      {
        Sid      = "DatabaseRead"
        Effect   = "Allow"
        Action   = ["rds:DescribeDBClusters", "rds:DescribeDBInstances"]
        Resource = local.database_arns
      },
    ],
    length(local.valkey_group_arns) == 0 ? [] : [
      {
        Sid      = "ValkeyRead"
        Effect   = "Allow"
        Action   = ["elasticache:DescribeReplicationGroups"]
        Resource = local.valkey_group_arns
      },
    ],
  )
}

resource "aws_iam_role" "console_read" {
  count = var.console_read_role_enabled ? 1 : 0

  name = local.console_read_role_name
  # No sts:ExternalId condition: AwsClientFactory sends none. The session name
  # it uses is laravel-awsops-<app id>.
  assume_role_policy = jsonencode({
    Version = "2012-10-17"
    Statement = [
      {
        Effect    = "Allow"
        Principal = { AWS = concat([local.ops_task_role_arn], var.console_read_trusted_role_arns) }
        Action    = ["sts:AssumeRole"]
        Condition = { StringLike = { "sts:RoleSessionName" = "laravel-awsops-*" } }
      },
    ]
  })

  tags = local.tags

  # IAM validates trust principals at creation.
  depends_on = [aws_iam_role.ops_task]
}

resource "aws_iam_role_policy" "console_read" {
  count = var.console_read_role_enabled ? 1 : 0

  name = "console-read"
  role = aws_iam_role.console_read[0].id
  policy = jsonencode({
    Version   = "2012-10-17"
    Statement = local.console_read_statements
  })
}
