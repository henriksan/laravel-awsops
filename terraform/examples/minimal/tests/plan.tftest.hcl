# The example's own plan against mocked providers: the house rules are
# asserted on output.security_posture, which the module reads from the
# planned resources themselves.

mock_provider "aws" {
  source = "../../modules/laravel-fargate-app/tests/mocks"
}

mock_provider "aws" {
  alias  = "us_west_2"
  source = "../../modules/laravel-fargate-app/tests/mocks"
}

variables {
  domain_name       = "app.example.com"
  route53_zone_id   = "Z0123456789EXAMPLE"
  github_repository = "acme/app"
  infra_mode        = "minimal"
}

run "plans_one_nat_gateway" {
  command = plan

  assert {
    condition = (
      length(output.nat_gateway_ids) == 1 &&
      output.security_posture.nat.created_nat_gateways == 1 &&
      output.security_posture.nat.created_eips == 1 &&
      output.security_posture.nat.app_default_routes == 1
    )
    error_message = "The example plans exactly one NAT gateway, one Elastic IP and one app default route."
  }
}

run "plans_one_nat_in_max" {
  command = plan

  variables {
    infra_mode = "max"
  }

  assert {
    condition = (
      length(output.nat_gateway_ids) == 1 &&
      output.security_posture.nat.created_nat_gateways == 1 &&
      output.security_posture.nat.created_eips == 1 &&
      output.security_posture.nat.app_default_routes == 1
    )
    error_message = "The largest mode still plans exactly one NAT gateway."
  }
}

run "buckets_are_private" {
  command = plan

  assert {
    condition     = keys(output.security_posture.buckets) == ["files"]
    error_message = "The example's bucket is in the posture."
  }

  assert {
    condition = alltrue([for b in values(output.security_posture.buckets) : (
      b.block_public_acls && b.block_public_policy && b.ignore_public_acls && b.restrict_public_buckets &&
      b.object_ownership == "BucketOwnerEnforced" &&
      b.denies_plain_http &&
      b.allow_statements == 0 &&
      b.force_destroy == false
    )])
    error_message = "Every bucket blocks public access, enforces the owner, denies plain HTTP, allows nothing and is never force-destroyed."
  }
}

run "storage_is_encrypted" {
  command = plan

  assert {
    condition     = jsonencode(output.security_posture.database.storage_encrypted) == jsonencode([true])
    error_message = "The Aurora cluster's storage is encrypted."
  }

  assert {
    condition     = jsonencode(output.security_posture.buckets["files"].sse_algorithms) == jsonencode(["AES256"])
    error_message = "The bucket is encrypted."
  }

  assert {
    condition     = jsonencode(output.security_posture.valkey) == jsonencode({ cache = { at_rest_encryption = true, transit_encryption = true } })
    error_message = "The cache is encrypted at rest and in transit."
  }

  assert {
    condition     = output.security_posture.ecr.encryption_type == "AES256" && output.security_posture.ecr.scan_on_push == true
    error_message = "ECR encrypts and scans on push."
  }
}

run "database_is_not_public" {
  command = plan

  assert {
    condition = (
      output.security_posture.database.managed == true &&
      jsonencode(output.security_posture.database.publicly_accessible) == jsonencode([false]) &&
      jsonencode(output.security_posture.database.ingress_cidrs) == jsonencode([]) &&
      jsonencode(output.security_posture.database.deletion_protection) == jsonencode([true]) &&
      jsonencode(output.security_posture.database.skip_final_snapshot) == jsonencode([false])
    )
    error_message = "The database is not public, reachable from no CIDR, protected from deletion and snapshotted at the end."
  }
}

run "task_roles_are_least_privilege" {
  command = plan

  assert {
    condition = toset(output.security_posture.iam.web_task_actions) == toset([
      "ssmmessages:CreateControlChannel", "ssmmessages:CreateDataChannel", "ssmmessages:OpenControlChannel", "ssmmessages:OpenDataChannel",
      "s3:ListBucket", "s3:GetObject", "s3:PutObject", "s3:DeleteObject",
    ])
    error_message = "The web task may use ECS Exec and its bucket, nothing else."
  }

  assert {
    condition = toset(output.security_posture.iam.web_task_resources) == toset([
      "*", "arn:aws:s3:::example-files-123456789012", "arn:aws:s3:::example-files-123456789012/*",
    ])
    error_message = "The web task's resources are ECS Exec's and its bucket."
  }

  assert {
    condition     = toset(output.security_posture.iam.ops_task_actions) == toset(concat(output.security_posture.iam.web_task_actions, ["sts:AssumeRole"]))
    error_message = "The ops task has the web task's actions plus assuming the console read role."
  }

  assert {
    condition     = toset(output.security_posture.iam.ops_task_resources) == toset(concat(output.security_posture.iam.web_task_resources, ["arn:aws:iam::123456789012:role/example-console-read"]))
    error_message = "The ops task may assume only this app's console read role."
  }

  assert {
    condition = toset(output.security_posture.iam.console_read_actions) == toset([
      "ecs:DescribeServices", "ecs:ListTasks", "ecs:DescribeTasks",
      "application-autoscaling:DescribeScalableTargets", "application-autoscaling:DescribeScalingPolicies", "application-autoscaling:DescribeScalingActivities",
      "logs:StartQuery", "logs:GetQueryResults", "logs:StopQuery", "logs:FilterLogEvents",
      "cloudwatch:GetMetricData", "cloudwatch:DescribeAlarms", "cloudwatch:DescribeAlarmHistory",
      "rds:DescribeDBClusters", "rds:DescribeDBInstances",
      "elasticache:DescribeReplicationGroups",
      "ce:GetCostAndUsage", "ce:GetCostForecast",
    ])
    error_message = "The console read role grants exactly the read layer's operations (Aurora and the cache)."
  }

  assert {
    condition = (
      output.security_posture.iam.execution_managed_policy == "arn:aws:iam::aws:policy/service-role/AmazonECSTaskExecutionRolePolicy" &&
      jsonencode(output.security_posture.iam.execution_app_secret_actions) == jsonencode(["secretsmanager:GetSecretValue"])
    )
    error_message = "The execution role has AWS's task execution policy and reads only the app secret."
  }

  assert {
    condition = toset(output.security_posture.iam.deploy_pass_role_resources) == toset([
      "arn:aws:iam::123456789012:role/example-execution",
      "arn:aws:iam::123456789012:role/example-web-task",
      "arn:aws:iam::123456789012:role/example-ops-task",
    ])
    error_message = "The deploy role passes only this app's roles."
  }

  assert {
    condition = alltrue([
      for a in concat(
        output.security_posture.iam.web_task_actions,
        output.security_posture.iam.ops_task_actions,
        output.security_posture.iam.console_read_actions,
        output.security_posture.iam.execution_app_secret_actions,
      ) : a != "*" && !endswith(a, ":*")
    ])
    error_message = "No task, read or execution action is a wildcard."
  }

  assert {
    condition = alltrue([
      for a in output.security_posture.iam.web_task_actions : alltrue([
        for p in ["ecs:", "logs:", "ce:", "cloudwatch:", "secretsmanager:", "ssm:", "iam:", "sts:"] : !startswith(a, p)
      ])
    ])
    error_message = "The web task has nothing of the console, secrets, IAM or STS."
  }
}

run "wires_the_console_mapping" {
  command = plan

  assert {
    condition = (
      output.ops_aws_app.cluster == "example" &&
      output.ops_aws_app.services.web.container == "web" &&
      output.ops_aws_app.role_arn == "arn:aws:iam::123456789012:role/example-console-read" &&
      jsonencode(output.ops_registry.aws_log_groups) == jsonencode(["/ecs/example"]) &&
      output.web_url == "https://app.example.com"
    )
    error_message = "The example wires the console mapping and the web URL."
  }
}

# An unknown infra_mode is rejected by the module's own validation, tested in
# the module suite (modes.tftest.hcl): expect_failures cannot name a child
# module's variable (module.app.var.infra_mode), and this root does not
# validate the mode itself.
