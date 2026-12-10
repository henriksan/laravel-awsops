mock_provider "aws" {
  source = "./tests/mocks"
}

mock_provider "aws" {
  alias  = "us_west_2"
  source = "./tests/mocks"
}

variables {
  name              = "shop"
  domain_name       = "shop.example.com"
  route53_zone_id   = "Z0123456789EXAMPLE"
  s3_buckets        = { files = {} }
  github_repository = "acme/shop"
}

# Task roles

run "web_task_role_is_least_privilege" {
  command = plan

  assert {
    condition = toset(flatten([for s in jsondecode(aws_iam_role_policy.web_task.policy).Statement : s.Action])) == toset([
      "ssmmessages:CreateControlChannel", "ssmmessages:CreateDataChannel", "ssmmessages:OpenControlChannel", "ssmmessages:OpenDataChannel",
      "s3:ListBucket", "s3:GetObject", "s3:PutObject", "s3:DeleteObject",
    ])
    error_message = "The web task role has exactly ECS Exec and this app's bucket actions."
  }

  assert {
    condition     = alltrue([for a in flatten([for s in jsondecode(aws_iam_role_policy.web_task.policy).Statement : s.Action]) : !strcontains(a, "*")])
    error_message = "No web task action is a wildcard."
  }

  assert {
    condition = alltrue(flatten([
      for s in jsondecode(aws_iam_role_policy.web_task.policy).Statement : [
        for r in s.Resource : contains(["arn:aws:s3:::shop-files-123456789012", "arn:aws:s3:::shop-files-123456789012/*"], r)
      ] if anytrue([for a in s.Action : startswith(a, "s3:")])
    ]))
    error_message = "S3 actions reach only this app's bucket."
  }

  assert {
    condition = alltrue([
      for a in flatten([for s in jsondecode(aws_iam_role_policy.web_task.policy).Statement : s.Action]) : alltrue([
        for p in ["ecs:", "logs:", "ce:", "cloudwatch:", "secretsmanager:", "ssm:", "iam:", "sts:", "rds:", "elasticache:", "application-autoscaling:"] : !startswith(a, p)
      ])
    ])
    error_message = "The web task role has nothing of the console, secrets or IAM."
  }
}

run "no_s3_without_buckets" {
  command = plan

  variables {
    s3_buckets = {}
  }

  assert {
    condition = toset(flatten([for s in jsondecode(aws_iam_role_policy.web_task.policy).Statement : s.Action])) == toset([
      "ssmmessages:CreateControlChannel", "ssmmessages:CreateDataChannel", "ssmmessages:OpenControlChannel", "ssmmessages:OpenDataChannel",
    ])
    error_message = "Without buckets the web task role has only ECS Exec."
  }
}

run "ops_task_role_only_adds_assume_read" {
  command = plan

  assert {
    condition = toset(flatten([for s in jsondecode(aws_iam_role_policy.ops_task.policy).Statement : s.Action])) == setunion(
      toset(flatten([for s in jsondecode(aws_iam_role_policy.web_task.policy).Statement : s.Action])),
      toset(["sts:AssumeRole"]),
    )
    error_message = "The ops task role is the web task role plus sts:AssumeRole."
  }

  assert {
    condition     = one([for s in jsondecode(aws_iam_role_policy.ops_task.policy).Statement : s.Resource if contains(s.Action, "sts:AssumeRole")]) == ["arn:aws:iam::123456789012:role/shop-console-read"]
    error_message = "The ops task role assumes only this app's console read role."
  }
}

run "ops_task_without_read_role" {
  command = plan

  variables {
    console_read_role_enabled = false
  }

  assert {
    condition     = length(aws_iam_role.console_read) == 0
    error_message = "No console read role when disabled."
  }

  assert {
    condition     = !contains(flatten([for s in jsondecode(aws_iam_role_policy.ops_task.policy).Statement : s.Action]), "sts:AssumeRole")
    error_message = "The ops task role assumes nothing when the read role is disabled."
  }
}

# Execution role

run "execution_role_is_standard_plus_own_secret" {
  command = plan

  assert {
    condition     = aws_iam_role_policy_attachment.execution_managed.policy_arn == "arn:aws:iam::aws:policy/service-role/AmazonECSTaskExecutionRolePolicy"
    error_message = "The execution role carries AWS's task execution policy."
  }

  assert {
    condition     = jsondecode(aws_iam_role_policy.execution_app_secret.policy).Statement[0].Action == ["secretsmanager:GetSecretValue"]
    error_message = "The execution role only reads the app secret."
  }

  assert {
    condition     = jsondecode(aws_iam_role_policy.execution_app_secret.policy).Statement[0].Resource == ["arn:aws:secretsmanager:eu-west-1:123456789012:secret:shop/app-??????"]
    error_message = "The execution role reads only this app's secret."
  }

  assert {
    condition     = jsondecode(aws_iam_role.execution.assume_role_policy).Statement[0].Principal.Service == "ecs-tasks.amazonaws.com"
    error_message = "Only ECS tasks assume the execution role."
  }

  assert {
    condition     = jsondecode(aws_iam_role.execution.assume_role_policy).Statement[0].Condition.StringEquals["aws:SourceAccount"] == "123456789012"
    error_message = "The execution role trust is pinned to this account."
  }
}

run "execution_role_reads_only_the_db_secret" {
  command = plan

  override_resource {
    target          = aws_rds_cluster.this
    override_during = plan
    values = {
      master_user_secret = [{ secret_arn = "arn:aws:secretsmanager:eu-west-1:123456789012:secret:rds!cluster-test-AbCdEf", kms_key_id = "k", secret_status = "active" }]
    }
  }

  assert {
    condition     = jsondecode(aws_iam_role_policy.execution_database_secret[0].policy).Statement[0].Resource == ["arn:aws:secretsmanager:eu-west-1:123456789012:secret:rds!cluster-test-AbCdEf"]
    error_message = "The execution role reads only the database's own secret."
  }

  assert {
    condition     = jsondecode(aws_iam_role_policy.execution_database_secret[0].policy).Statement[0].Action == ["secretsmanager:GetSecretValue"]
    error_message = "The database secret is only read."
  }
}

run "execution_role_for_existing_db_secret" {
  command = plan

  variables {
    database_type     = "existing"
    existing_database = { host = "db.internal.example", name = "shop", secret_arn = "arn:aws:secretsmanager:eu-west-1:123456789012:secret:shop-db-AbCdEf" }
  }

  assert {
    condition     = jsondecode(aws_iam_role_policy.execution_database_secret[0].policy).Statement[0].Resource == ["arn:aws:secretsmanager:eu-west-1:123456789012:secret:shop-db-AbCdEf"]
    error_message = "The execution role reads the existing database's secret."
  }
}

run "execution_role_for_existing_db_without_secret" {
  command = plan

  variables {
    database_type     = "existing"
    existing_database = { host = "db.internal.example", name = "shop" }
  }

  assert {
    condition     = length(aws_iam_role_policy.execution_database_secret) == 0
    error_message = "No database secret policy without a database secret."
  }
}

# Console read role

run "console_read_grants_exactly_read_operations" {
  command = plan

  assert {
    condition = toset(flatten([for s in jsondecode(aws_iam_role_policy.console_read[0].policy).Statement : s.Action])) == toset([
      "ecs:DescribeServices", "ecs:ListTasks", "ecs:DescribeTasks",
      "application-autoscaling:DescribeScalableTargets", "application-autoscaling:DescribeScalingPolicies", "application-autoscaling:DescribeScalingActivities",
      "logs:StartQuery", "logs:GetQueryResults", "logs:StopQuery", "logs:FilterLogEvents",
      "cloudwatch:GetMetricData", "cloudwatch:DescribeAlarms", "cloudwatch:DescribeAlarmHistory",
      "rds:DescribeDBClusters", "rds:DescribeDBInstances",
      "elasticache:DescribeReplicationGroups",
      "ce:GetCostAndUsage", "ce:GetCostForecast",
    ])
    error_message = "The console read role grants exactly AwsAppClients::ReadOperations."
  }
}

run "console_read_is_scoped" {
  command = plan

  assert {
    condition     = one([for s in jsondecode(aws_iam_role_policy.console_read[0].policy).Statement : s.Condition.ArnEquals["ecs:cluster"] if s.Sid == "EcsRead"]) == "arn:aws:ecs:eu-west-1:123456789012:cluster/shop"
    error_message = "ECS reads are limited to this cluster."
  }

  assert {
    condition = one([for s in jsondecode(aws_iam_role_policy.console_read[0].policy).Statement : s.Resource if s.Sid == "LogsRead"]) == [
      "arn:aws:logs:eu-west-1:123456789012:log-group:/ecs/shop:*",
      "arn:aws:logs:eu-west-1:123456789012:log-group:/aws/ecs/containerinsights/shop/performance:*",
    ]
    error_message = "Log reads are limited to this app's log groups."
  }

  assert {
    condition = one([for s in jsondecode(aws_iam_role_policy.console_read[0].policy).Statement : s.Resource if s.Sid == "DatabaseRead"]) == [
      "arn:aws:rds:eu-west-1:123456789012:cluster:shop",
      "arn:aws:rds:eu-west-1:123456789012:db:shop-*",
    ]
    error_message = "Database reads are limited to this app's Aurora cluster and its instances."
  }

  assert {
    condition     = one([for s in jsondecode(aws_iam_role_policy.console_read[0].policy).Statement : s.Resource if s.Sid == "ValkeyRead"]) == ["arn:aws:elasticache:eu-west-1:123456789012:replicationgroup:shop-cache"]
    error_message = "Valkey reads are limited to this app's groups."
  }
}

run "console_read_never_grants_secrets_or_env" {
  command = plan

  assert {
    condition = alltrue([
      for a in flatten([for s in jsondecode(aws_iam_role_policy.console_read[0].policy).Statement : s.Action]) : (
        !contains(["ecs:DescribeTaskDefinition", "iam:PassRole"], a) &&
        !startswith(a, "secretsmanager:") && !startswith(a, "ssm:") && !startswith(a, "kms:") &&
        !endswith(a, "*")
      )
    ])
    error_message = "The console read role never reads task definitions, secrets, parameters or keys, and never passes roles."
  }
}

run "console_read_follows_rds" {
  command = plan

  variables {
    database_type = "rds"
  }

  assert {
    condition     = one([for s in jsondecode(aws_iam_role_policy.console_read[0].policy).Statement : s.Resource if s.Sid == "DatabaseRead"]) == ["arn:aws:rds:eu-west-1:123456789012:db:shop"]
    error_message = "With RDS, database reads cover the one instance."
  }
}

run "console_read_follows_a_bare_stack" {
  command = plan

  variables {
    database_type        = "existing"
    existing_database    = { host = "db.internal.example", name = "shop" }
    valkey_cache_enabled = false
  }

  assert {
    condition     = length(toset(flatten([for s in jsondecode(aws_iam_role_policy.console_read[0].policy).Statement : s.Action]))) == 15
    error_message = "Without a known database or Valkey the read role has 15 actions."
  }

  assert {
    condition = alltrue([
      for a in flatten([for s in jsondecode(aws_iam_role_policy.console_read[0].policy).Statement : s.Action]) : !startswith(a, "rds:") && !startswith(a, "elasticache:")
    ])
    error_message = "No rds: or elasticache: action without a database or Valkey to read."
  }
}

run "console_read_follows_the_queue" {
  command = plan

  variables {
    valkey_queue_enabled = true
  }

  assert {
    condition = one([for s in jsondecode(aws_iam_role_policy.console_read[0].policy).Statement : s.Resource if s.Sid == "ValkeyRead"]) == [
      "arn:aws:elasticache:eu-west-1:123456789012:replicationgroup:shop-cache",
      "arn:aws:elasticache:eu-west-1:123456789012:replicationgroup:shop-queue",
    ]
    error_message = "Valkey reads cover the cache and the queue group."
  }
}

run "console_read_trust_same_account" {
  command = plan

  assert {
    condition     = jsondecode(aws_iam_role.console_read[0].assume_role_policy).Statement[0].Principal.AWS == ["arn:aws:iam::123456789012:role/shop-ops-task"]
    error_message = "By default only this app's ops task role assumes the read role."
  }

  assert {
    condition     = jsondecode(aws_iam_role.console_read[0].assume_role_policy).Statement[0].Condition.StringLike["sts:RoleSessionName"] == "laravel-awsops-*"
    error_message = "Sessions must be named laravel-awsops-*."
  }

  assert {
    condition     = !strcontains(aws_iam_role.console_read[0].assume_role_policy, "ExternalId")
    error_message = "The trust has no ExternalId (AwsClientFactory sends none)."
  }
}

run "console_read_trust_cross_account" {
  command = plan

  variables {
    console_read_trusted_role_arns = ["arn:aws:iam::111111111111:role/console-task"]
  }

  assert {
    condition = jsondecode(aws_iam_role.console_read[0].assume_role_policy).Statement[0].Principal.AWS == [
      "arn:aws:iam::123456789012:role/shop-ops-task",
      "arn:aws:iam::111111111111:role/console-task",
    ]
    error_message = "A cross-account console role is trusted next to the ops task role."
  }

  assert {
    condition     = jsondecode(aws_iam_role.console_read[0].assume_role_policy).Statement[0].Condition.StringLike["sts:RoleSessionName"] == "laravel-awsops-*"
    error_message = "Sessions must be named laravel-awsops-*."
  }

  assert {
    condition     = !strcontains(aws_iam_role.console_read[0].assume_role_policy, "ExternalId")
    error_message = "The trust has no ExternalId."
  }
}

run "rejects_a_non_role_trusted_arn" {
  command = plan

  variables {
    console_read_trusted_role_arns = ["arn:aws:iam::123456789012:user/alice"]
  }

  expect_failures = [var.console_read_trusted_role_arns]
}

# GitHub deploy role

run "deploy_role_is_main_only" {
  command = plan

  assert {
    condition     = jsondecode(aws_iam_role.github_deploy[0].assume_role_policy).Statement[0].Principal.Federated == "arn:aws:iam::123456789012:oidc-provider/token.actions.githubusercontent.com"
    error_message = "The deploy role trusts the account's GitHub OIDC provider."
  }

  assert {
    condition     = jsondecode(aws_iam_role.github_deploy[0].assume_role_policy).Statement[0].Action == ["sts:AssumeRoleWithWebIdentity"]
    error_message = "The deploy role is assumed with a web identity."
  }

  assert {
    condition     = jsondecode(aws_iam_role.github_deploy[0].assume_role_policy).Statement[0].Condition.StringEquals["token.actions.githubusercontent.com:sub"] == "repo:acme/shop:ref:refs/heads/main"
    error_message = "Only the main branch of the repository deploys."
  }

  assert {
    condition     = jsondecode(aws_iam_role.github_deploy[0].assume_role_policy).Statement[0].Condition.StringEquals["token.actions.githubusercontent.com:aud"] == "sts.amazonaws.com"
    error_message = "The token audience is STS."
  }

  assert {
    condition     = !can(jsondecode(aws_iam_role.github_deploy[0].assume_role_policy).Statement[0].Condition.StringLike)
    error_message = "The deploy trust has no wildcard (StringLike) condition."
  }
}

run "deploy_role_passes_only_this_apps_roles" {
  command = plan

  assert {
    condition = one([for s in jsondecode(aws_iam_role_policy.github_deploy[0].policy).Statement : s.Resource if s.Sid == "PassRole"]) == [
      "arn:aws:iam::123456789012:role/shop-execution",
      "arn:aws:iam::123456789012:role/shop-web-task",
      "arn:aws:iam::123456789012:role/shop-ops-task",
    ]
    error_message = "The deploy role passes only this app's three roles."
  }

  assert {
    condition     = one([for s in jsondecode(aws_iam_role_policy.github_deploy[0].policy).Statement : s.Condition.StringEquals["iam:PassedToService"] if s.Sid == "PassRole"]) == "ecs-tasks.amazonaws.com"
    error_message = "Roles are passed only to ECS tasks."
  }

  assert {
    condition     = one([for s in jsondecode(aws_iam_role_policy.github_deploy[0].policy).Statement : s.Resource if s.Sid == "EcrPush"]) == ["arn:aws:ecr:eu-west-1:123456789012:repository/shop"]
    error_message = "Images are pushed only to this app's repository."
  }

  assert {
    condition = one([for s in jsondecode(aws_iam_role_policy.github_deploy[0].policy).Statement : s.Resource if s.Sid == "Services"]) == [
      "arn:aws:ecs:eu-west-1:123456789012:service/shop/shop-web",
      "arn:aws:ecs:eu-west-1:123456789012:service/shop/shop-ops",
    ]
    error_message = "Only this app's two services are updated."
  }

  assert {
    condition = alltrue([
      for a in flatten([for s in jsondecode(aws_iam_role_policy.github_deploy[0].policy).Statement : s.Action]) : (
        !startswith(a, "secretsmanager:") && !startswith(a, "ssm:") && !startswith(a, "kms:") && !contains(["iam:*", "*"], a)
      )
    ])
    error_message = "The deploy role reads no secrets, parameters or keys and has no wildcard action."
  }
}

run "oidc_provider_created" {
  command = plan

  assert {
    condition     = length(aws_iam_openid_connect_provider.github) == 1
    error_message = "The OIDC provider is created when none is given."
  }
}

run "oidc_provider_reused" {
  command = plan

  variables {
    github_oidc_provider_arn = "arn:aws:iam::123456789012:oidc-provider/token.actions.githubusercontent.com"
  }

  assert {
    condition     = length(aws_iam_openid_connect_provider.github) == 0
    error_message = "An existing OIDC provider is reused, not created."
  }

  assert {
    condition     = jsondecode(aws_iam_role.github_deploy[0].assume_role_policy).Statement[0].Principal.Federated == "arn:aws:iam::123456789012:oidc-provider/token.actions.githubusercontent.com"
    error_message = "The trust uses the given provider."
  }
}

run "no_deploy_role_without_repository" {
  command = plan

  variables {
    github_repository = null
  }

  assert {
    condition     = length(aws_iam_role.github_deploy) == 0 && length(aws_iam_openid_connect_provider.github) == 0
    error_message = "No deploy role and no OIDC provider without a repository."
  }

  assert {
    condition     = output.github_deploy_role_arn == null
    error_message = "The deploy role output is null without a repository."
  }
}

run "rejects_a_bad_repository" {
  command = plan

  variables {
    github_repository = "acme"
  }

  expect_failures = [var.github_repository]
}
