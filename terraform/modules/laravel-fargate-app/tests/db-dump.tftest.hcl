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

run "no_dump_resources_by_default" {
  command = plan

  assert {
    condition     = length(aws_ecs_task_definition.db_dump) == 0 && length(aws_s3_bucket.db_dumps) == 0 && length(aws_iam_role.db_dump_task) == 0
    error_message = "Without db_dump_enabled there is no dump task, bucket or role."
  }

  assert {
    condition = one([for s in jsondecode(aws_iam_role_policy.github_deploy[0].policy).Statement : s.Resource if s.Sid == "PassRole"]) == [
      "arn:aws:iam::123456789012:role/shop-execution",
      "arn:aws:iam::123456789012:role/shop-web-task",
      "arn:aws:iam::123456789012:role/shop-ops-task",
    ]
    error_message = "Without db_dump_enabled the deploy role passes only the three app roles."
  }

  assert {
    condition = one([for s in jsondecode(aws_iam_role_policy.github_deploy[0].policy).Statement : s.Resource if s.Sid == "RunTask"]) == [
      "arn:aws:ecs:eu-west-1:123456789012:task-definition/shop-web:*",
      "arn:aws:ecs:eu-west-1:123456789012:task-definition/shop-ops:*",
    ]
    error_message = "Without db_dump_enabled the deploy role runs only the two app families."
  }

  assert {
    condition     = length([for s in jsondecode(aws_iam_role_policy.github_deploy[0].policy).Statement : s if s.Sid == "DumpDownloads"]) == 0
    error_message = "Without db_dump_enabled the deploy role cannot read dumps."
  }

  assert {
    condition     = keys(output.security_posture.buckets) == ["files"]
    error_message = "Without db_dump_enabled the posture lists only the app's buckets."
  }
}

run "dump_task_only_puts_objects" {
  command = plan

  variables {
    db_dump_enabled = true
  }

  assert {
    condition     = length(jsondecode(aws_iam_role_policy.db_dump_task[0].policy).Statement) == 1
    error_message = "The dump task role has one statement."
  }

  assert {
    condition     = jsondecode(aws_iam_role_policy.db_dump_task[0].policy).Statement[0].Action == ["s3:PutObject"]
    error_message = "The dump task role can only put objects."
  }

  assert {
    condition     = jsondecode(aws_iam_role_policy.db_dump_task[0].policy).Statement[0].Resource == ["arn:aws:s3:::shop-db-dumps-123456789012/*"]
    error_message = "The dump task role writes only into the dumps bucket."
  }

  assert {
    condition     = output.security_posture.iam.db_dump_task_actions == tolist(["s3:PutObject"])
    error_message = "The posture reads the dump task role's actions."
  }
}

run "dump_bucket_is_private_and_short_lived" {
  command = plan

  variables {
    db_dump_enabled = true
  }

  assert {
    condition = alltrue([
      aws_s3_bucket_public_access_block.db_dumps[0].block_public_acls,
      aws_s3_bucket_public_access_block.db_dumps[0].block_public_policy,
      aws_s3_bucket_public_access_block.db_dumps[0].ignore_public_acls,
      aws_s3_bucket_public_access_block.db_dumps[0].restrict_public_buckets,
    ])
    error_message = "The dumps bucket blocks all public access."
  }

  assert {
    condition     = one([for r in aws_s3_bucket_ownership_controls.db_dumps[0].rule : r.object_ownership]) == "BucketOwnerEnforced"
    error_message = "The dumps bucket has no ACLs."
  }

  assert {
    condition     = flatten([for r in aws_s3_bucket_server_side_encryption_configuration.db_dumps[0].rule : [for d in r.apply_server_side_encryption_by_default : d.sse_algorithm]]) == ["AES256"]
    error_message = "The dumps bucket is encrypted."
  }

  assert {
    condition     = length([for r in aws_s3_bucket_lifecycle_configuration.db_dumps[0].rule : r if length(r.expiration) > 0 && r.expiration[0].days == 1]) == 1
    error_message = "Dumps expire after one day."
  }

  assert {
    condition     = length(jsondecode(aws_s3_bucket_policy.db_dumps[0].policy).Statement) == 1
    error_message = "The dumps bucket policy has one statement."
  }

  assert {
    condition = alltrue([
      for s in jsondecode(aws_s3_bucket_policy.db_dumps[0].policy).Statement : s.Effect == "Deny" && s.Condition.Bool["aws:SecureTransport"] == "false"
    ])
    error_message = "The dumps bucket only denies plain HTTP."
  }

  assert {
    condition     = aws_s3_bucket.db_dumps[0].force_destroy == false
    error_message = "The dumps bucket is never force-destroyed."
  }

  assert {
    condition = output.security_posture.buckets["_db_dumps"] == {
      block_public_acls       = true
      block_public_policy     = true
      ignore_public_acls      = true
      restrict_public_buckets = true
      object_ownership        = "BucketOwnerEnforced"
      sse_algorithms          = ["AES256"]
      denies_plain_http       = true
      allow_statements        = 0
      force_destroy           = false
    }
    error_message = "The posture mirrors the dumps bucket's settings."
  }
}

run "dump_task_definition" {
  command = plan

  variables {
    db_dump_enabled = true
  }

  # The Aurora endpoint, its secret and the role ARN are unknown at plan; pin them
  # so the container definition is known.
  override_resource {
    target          = aws_rds_cluster.this
    override_during = plan
    values = {
      endpoint           = "shop.cluster-test.eu-west-1.rds.amazonaws.com"
      master_user_secret = [{ secret_arn = "arn:aws:secretsmanager:eu-west-1:123456789012:secret:rds!cluster-test-AbCdEf", kms_key_id = "k", secret_status = "active" }]
    }
  }

  override_resource {
    target          = aws_iam_role.db_dump_task
    override_during = plan
    values = {
      arn = "arn:aws:iam::123456789012:role/shop-db-dump-task"
    }
  }

  assert {
    condition     = aws_ecs_task_definition.db_dump[0].family == "shop-db-dump"
    error_message = "The dump family is <name>-db-dump."
  }

  assert {
    condition     = length(jsondecode(aws_ecs_task_definition.db_dump[0].container_definitions)) == 1
    error_message = "The dump task has one container."
  }

  assert {
    condition     = jsondecode(aws_ecs_task_definition.db_dump[0].container_definitions)[0].name == "db-dump"
    error_message = "The container is named db-dump."
  }

  assert {
    condition     = jsondecode(aws_ecs_task_definition.db_dump[0].container_definitions)[0].image == "public.ecr.aws/docker/library/postgres:17-alpine"
    error_message = "The dump runs the engine's postgres major on Alpine."
  }

  assert {
    condition     = jsondecode(aws_ecs_task_definition.db_dump[0].container_definitions)[0].logConfiguration.options["awslogs-group"] == "/ecs/shop"
    error_message = "The dump logs to the app's log group."
  }

  assert {
    condition     = jsondecode(aws_ecs_task_definition.db_dump[0].container_definitions)[0].logConfiguration.options["awslogs-stream-prefix"] == "db-dump"
    error_message = "The dump logs under its own stream prefix."
  }

  assert {
    condition     = [for s in jsondecode(aws_ecs_task_definition.db_dump[0].container_definitions)[0].secrets : s.name] == ["PGUSER", "PGPASSWORD"]
    error_message = "The credentials are injected as secrets."
  }

  assert {
    condition = alltrue([
      for s in jsondecode(aws_ecs_task_definition.db_dump[0].container_definitions)[0].secrets : startswith(s.valueFrom, "arn:aws:secretsmanager:eu-west-1:123456789012:secret:rds!cluster-test-AbCdEf:")
    ])
    error_message = "The credentials come from the database secret."
  }

  assert {
    condition     = { for e in jsondecode(aws_ecs_task_definition.db_dump[0].container_definitions)[0].environment : e.name => e.value }["PGSSLMODE"] == "require"
    error_message = "The dump connects over TLS."
  }

  assert {
    condition     = !contains([for e in jsondecode(aws_ecs_task_definition.db_dump[0].container_definitions)[0].environment : e.name], "PGPASSWORD")
    error_message = "No password in the plain environment."
  }

  assert {
    condition = alltrue([
      for needle in ["pg_dump", "rsa_padding_mode:oaep", "rm -f dump key", "sha256sum"] :
      strcontains(jsondecode(aws_ecs_task_definition.db_dump[0].container_definitions)[0].command[2], needle)
    ])
    error_message = "The dump is encrypted to the developer's key and the plaintext removed."
  }

  # Index comparison: the length of the text before each step's first occurrence.
  assert {
    condition = (
      !strcontains(jsondecode(aws_ecs_task_definition.db_dump[0].container_definitions)[0].command[2], "--only-show-errors dump ") &&
      length(split("rm -f dump key", jsondecode(aws_ecs_task_definition.db_dump[0].container_definitions)[0].command[2])[0]) <
      length(split("--only-show-errors key.enc", jsondecode(aws_ecs_task_definition.db_dump[0].container_definitions)[0].command[2])[0]) &&
      length(split("--only-show-errors key.enc", jsondecode(aws_ecs_task_definition.db_dump[0].container_definitions)[0].command[2])[0]) <
      length(split("--only-show-errors dump.enc", jsondecode(aws_ecs_task_definition.db_dump[0].container_definitions)[0].command[2])[0])
    )
    error_message = "The plaintext dump is removed before anything is uploaded, and only the ciphertexts are uploaded (dump never before dump.enc)."
  }

  assert {
    condition     = endswith(aws_ecs_task_definition.db_dump[0].task_role_arn, "role/shop-db-dump-task")
    error_message = "The dump task runs as the put-only dump role."
  }
}

run "dump_image_follows_the_engine_major" {
  command = plan

  variables {
    db_dump_enabled         = true
    database_engine_version = "16.4"
  }

  # The Aurora endpoint, its secret and the role ARN are unknown at plan; pin them
  # so the container definition is known.
  override_resource {
    target          = aws_rds_cluster.this
    override_during = plan
    values = {
      endpoint           = "shop.cluster-test.eu-west-1.rds.amazonaws.com"
      master_user_secret = [{ secret_arn = "arn:aws:secretsmanager:eu-west-1:123456789012:secret:rds!cluster-test-AbCdEf", kms_key_id = "k", secret_status = "active" }]
    }
  }

  override_resource {
    target          = aws_iam_role.db_dump_task
    override_during = plan
    values = {
      arn = "arn:aws:iam::123456789012:role/shop-db-dump-task"
    }
  }

  assert {
    condition     = endswith(jsondecode(aws_ecs_task_definition.db_dump[0].container_definitions)[0].image, "postgres:16-alpine")
    error_message = "The pg_dump image follows the database engine's major version."
  }
}

run "deploy_role_runs_and_downloads_dumps" {
  command = plan

  variables {
    db_dump_enabled = true
  }

  assert {
    condition     = contains(one([for s in jsondecode(aws_iam_role_policy.github_deploy[0].policy).Statement : s.Resource if s.Sid == "RunTask"]), "arn:aws:ecs:eu-west-1:123456789012:task-definition/shop-db-dump:*")
    error_message = "The deploy role runs the dump task."
  }

  assert {
    condition = one([for s in jsondecode(aws_iam_role_policy.github_deploy[0].policy).Statement : s.Resource if s.Sid == "RunTask"]) == [
      "arn:aws:ecs:eu-west-1:123456789012:task-definition/shop-web:*",
      "arn:aws:ecs:eu-west-1:123456789012:task-definition/shop-ops:*",
      "arn:aws:ecs:eu-west-1:123456789012:task-definition/shop-db-dump:*",
    ]
    error_message = "The deploy role still runs the two app families, plus the dump family."
  }

  assert {
    condition     = one([for s in jsondecode(aws_iam_role_policy.github_deploy[0].policy).Statement : s.Condition.ArnEquals["ecs:cluster"] if s.Sid == "RunTask"]) == "arn:aws:ecs:eu-west-1:123456789012:cluster/shop"
    error_message = "Tasks run only in this app's cluster."
  }

  assert {
    condition = one([for s in jsondecode(aws_iam_role_policy.github_deploy[0].policy).Statement : s.Resource if s.Sid == "PassRole"]) == [
      "arn:aws:iam::123456789012:role/shop-execution",
      "arn:aws:iam::123456789012:role/shop-web-task",
      "arn:aws:iam::123456789012:role/shop-ops-task",
      "arn:aws:iam::123456789012:role/shop-db-dump-task",
    ]
    error_message = "The deploy role passes the three app roles plus the dump task role."
  }

  assert {
    condition     = one([for s in jsondecode(aws_iam_role_policy.github_deploy[0].policy).Statement : s.Condition.StringEquals["iam:PassedToService"] if s.Sid == "PassRole"]) == "ecs-tasks.amazonaws.com"
    error_message = "Roles are still passed only to ECS tasks."
  }

  assert {
    condition     = one([for s in jsondecode(aws_iam_role_policy.github_deploy[0].policy).Statement : s.Action if s.Sid == "DumpDownloads"]) == ["s3:GetObject"]
    error_message = "The deploy role only reads dumps (to presign their downloads)."
  }

  assert {
    condition     = one([for s in jsondecode(aws_iam_role_policy.github_deploy[0].policy).Statement : s.Resource if s.Sid == "DumpDownloads"]) == ["arn:aws:s3:::shop-db-dumps-123456789012/*"]
    error_message = "The deploy role reads only the dumps bucket's objects."
  }

  assert {
    condition = alltrue([
      for a in flatten([for s in jsondecode(aws_iam_role_policy.github_deploy[0].policy).Statement : s.Action]) :
      !startswith(a, "secretsmanager:") && !startswith(a, "ssm:") && !startswith(a, "kms:") && !strcontains(a, "*")
    ])
    error_message = "The deploy role gets no secrets, parameters, keys or wildcard actions."
  }
}

run "dumps_work_with_an_existing_database_secret" {
  command = plan

  variables {
    db_dump_enabled   = true
    database_type     = "existing"
    existing_database = { host = "db.internal", name = "app", secret_arn = "arn:aws:secretsmanager:eu-west-1:123456789012:secret:app-db" }
  }

  override_resource {
    target          = aws_iam_role.db_dump_task
    override_during = plan
    values = {
      arn = "arn:aws:iam::123456789012:role/shop-db-dump-task"
    }
  }

  assert {
    condition     = { for e in jsondecode(aws_ecs_task_definition.db_dump[0].container_definitions)[0].environment : e.name => e.value }["PGHOST"] == "db.internal"
    error_message = "The dump connects to the existing database."
  }

  assert {
    condition = [for s in jsondecode(aws_ecs_task_definition.db_dump[0].container_definitions)[0].secrets : s.valueFrom] == [
      "arn:aws:secretsmanager:eu-west-1:123456789012:secret:app-db:username::",
      "arn:aws:secretsmanager:eu-west-1:123456789012:secret:app-db:password::",
    ]
    error_message = "The credentials come from the existing database's secret."
  }
}

run "rejects_dumps_without_database_credentials" {
  command = plan

  variables {
    db_dump_enabled   = true
    database_type     = "existing"
    existing_database = { host = "db.internal", name = "app" }
  }

  expect_failures = [var.db_dump_enabled]
}
