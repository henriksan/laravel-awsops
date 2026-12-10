# GitHub Actions deploy role: OIDC, the main branch of one repository only.
# It deploys (image push, task definitions, service updates, one-off tasks,
# log reads) and passes only this app's roles; it never runs terraform apply.
# With db_dump_enabled it also runs the dump task and presigns its downloads
# (db-dump.tf).

resource "aws_iam_openid_connect_provider" "github" {
  count = var.github_repository != null && var.github_oidc_provider_arn == null ? 1 : 0

  url            = "https://token.actions.githubusercontent.com"
  client_id_list = ["sts.amazonaws.com"]

  tags = local.tags
}

locals {
  # Built from the URL (D5); one provider per account, so reuse it when it exists.
  github_oidc_provider_arn = coalesce(
    var.github_oidc_provider_arn,
    "arn:${local.partition}:iam::${local.account_id}:oidc-provider/token.actions.githubusercontent.com",
  )

  ecs_arn_prefix     = "arn:${local.partition}:ecs:${local.region}:${local.account_id}"
  ecr_repository_arn = "arn:${local.partition}:ecr:${local.region}:${local.account_id}:repository/${local.ecr_repository_name}"
  service_arns = [
    "${local.ecs_arn_prefix}:service/${local.cluster_name}/${local.web_service_name}",
    "${local.ecs_arn_prefix}:service/${local.cluster_name}/${local.ops_service_name}",
  ]
  task_definition_arns = [
    "${local.ecs_arn_prefix}:task-definition/${local.web_family}:*",
    "${local.ecs_arn_prefix}:task-definition/${local.ops_family}:*",
  ]
}

resource "aws_iam_role" "github_deploy" {
  count = var.github_repository != null ? 1 : 0

  name = local.deploy_role_name
  assume_role_policy = jsonencode({
    Version = "2012-10-17"
    Statement = [
      {
        Effect    = "Allow"
        Principal = { Federated = local.github_oidc_provider_arn }
        Action    = ["sts:AssumeRoleWithWebIdentity"]
        Condition = {
          StringEquals = {
            "token.actions.githubusercontent.com:aud" = "sts.amazonaws.com"
            "token.actions.githubusercontent.com:sub" = "repo:${var.github_repository}:ref:refs/heads/main"
          }
        }
      },
    ]
  })

  tags = local.tags

  depends_on = [aws_iam_openid_connect_provider.github]
}

resource "aws_iam_role_policy" "github_deploy" {
  count = var.github_repository != null ? 1 : 0

  name = "deploy"
  role = aws_iam_role.github_deploy[0].id
  policy = jsonencode({
    Version = "2012-10-17"
    Statement = concat([
      {
        Sid      = "EcrLogin"
        Effect   = "Allow"
        Action   = ["ecr:GetAuthorizationToken"]
        Resource = ["*"]
      },
      {
        Sid    = "EcrPush"
        Effect = "Allow"
        Action = [
          "ecr:BatchCheckLayerAvailability",
          "ecr:BatchGetImage",
          "ecr:CompleteLayerUpload",
          "ecr:GetDownloadUrlForLayer",
          "ecr:InitiateLayerUpload",
          "ecr:PutImage",
          "ecr:UploadLayerPart",
        ]
        Resource = [local.ecr_repository_arn]
      },
      {
        Sid      = "TaskDefinitions"
        Effect   = "Allow"
        Action   = ["ecs:RegisterTaskDefinition", "ecs:DescribeTaskDefinition"]
        Resource = ["*"]
      },
      {
        Sid      = "Services"
        Effect   = "Allow"
        Action   = ["ecs:DescribeServices", "ecs:UpdateService"]
        Resource = local.service_arns
      },
      {
        Sid       = "RunTask"
        Effect    = "Allow"
        Action    = ["ecs:RunTask"]
        Resource  = concat(local.task_definition_arns, var.db_dump_enabled ? ["${local.ecs_arn_prefix}:task-definition/${local.db_dump_family}:*"] : [])
        Condition = { ArnEquals = { "ecs:cluster" = local.ecs_cluster_arn } }
      },
      {
        Sid      = "Tasks"
        Effect   = "Allow"
        Action   = ["ecs:DescribeTasks", "ecs:StopTask"]
        Resource = ["${local.ecs_arn_prefix}:task/${local.cluster_name}/*"]
      },
      {
        Sid       = "PassRole"
        Effect    = "Allow"
        Action    = ["iam:PassRole"]
        Resource  = concat([local.execution_role_arn, local.web_task_role_arn, local.ops_task_role_arn], var.db_dump_enabled ? [local.db_dump_task_role_arn] : [])
        Condition = { StringEquals = { "iam:PassedToService" = "ecs-tasks.amazonaws.com" } }
      },
      {
        Sid      = "Logs"
        Effect   = "Allow"
        Action   = ["logs:GetLogEvents", "logs:FilterLogEvents"]
        Resource = ["${local.log_group_arn}:*"]
      },
      ], var.db_dump_enabled ? [
      {
        Sid      = "DumpDownloads"
        Effect   = "Allow"
        Action   = ["s3:GetObject"]
        Resource = ["${local.db_dump_bucket_arn}/*"]
      },
    ] : [])
  })
}
