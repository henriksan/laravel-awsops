# Developer database dumps (opt-in: db_dump_enabled). The scaffolded
# aws-db-dump.yml runs the <name>-db-dump task once: pg_dump of the app's
# database, encrypted inside the task with a random AES key that is itself
# encrypted (RSA-OAEP-SHA256) to a public key the developer made for this run.
# The bucket only ever holds ciphertext, the private key never leaves the
# developer's computer, and every object expires after a day. The task role
# can only put objects; the deploy role runs the task and presigns the
# download links (github.tf).

locals {
  db_dump_family         = "${var.name}-db-dump"
  db_dump_bucket_name    = "${var.name}-db-dumps-${local.account_id}"
  db_dump_bucket_arn     = "arn:${local.partition}:s3:::${local.db_dump_bucket_name}"
  db_dump_task_role_name = "${var.name}-db-dump-task"
  db_dump_task_role_arn  = "${local.role_arn_prefix}${local.db_dump_task_role_name}"
  db_dump_image          = "public.ecr.aws/docker/library/postgres:${local.engine_major}-alpine"
}

resource "aws_s3_bucket" "db_dumps" {
  count = var.db_dump_enabled ? 1 : 0

  bucket        = local.db_dump_bucket_name
  force_destroy = false

  tags = merge(local.tags, { Name = local.db_dump_bucket_name })
}

resource "aws_s3_bucket_public_access_block" "db_dumps" {
  count = var.db_dump_enabled ? 1 : 0

  bucket                  = aws_s3_bucket.db_dumps[0].id
  block_public_acls       = true
  block_public_policy     = true
  ignore_public_acls      = true
  restrict_public_buckets = true
}

resource "aws_s3_bucket_ownership_controls" "db_dumps" {
  count = var.db_dump_enabled ? 1 : 0

  bucket = aws_s3_bucket.db_dumps[0].id

  rule {
    object_ownership = "BucketOwnerEnforced"
  }
}

resource "aws_s3_bucket_server_side_encryption_configuration" "db_dumps" {
  count = var.db_dump_enabled ? 1 : 0

  bucket = aws_s3_bucket.db_dumps[0].id

  rule {
    apply_server_side_encryption_by_default {
      sse_algorithm = "AES256"
    }
    bucket_key_enabled = true
  }
}

resource "aws_s3_bucket_lifecycle_configuration" "db_dumps" {
  count = var.db_dump_enabled ? 1 : 0

  bucket = aws_s3_bucket.db_dumps[0].id

  rule {
    id     = "expire"
    status = "Enabled"

    filter {}

    expiration {
      days = 1
    }

    abort_incomplete_multipart_upload {
      days_after_initiation = 1
    }
  }
}

resource "aws_s3_bucket_policy" "db_dumps" {
  count = var.db_dump_enabled ? 1 : 0

  bucket = aws_s3_bucket.db_dumps[0].id
  policy = jsonencode({
    Version = "2012-10-17"
    Statement = [
      {
        Sid       = "DenyInsecureTransport"
        Effect    = "Deny"
        Principal = "*"
        Action    = ["s3:*"]
        Resource  = [local.db_dump_bucket_arn, "${local.db_dump_bucket_arn}/*"]
        Condition = { Bool = { "aws:SecureTransport" = "false" } }
      },
    ]
  })

  depends_on = [aws_s3_bucket_public_access_block.db_dumps]
}

resource "aws_iam_role" "db_dump_task" {
  count = var.db_dump_enabled ? 1 : 0

  name               = local.db_dump_task_role_name
  assume_role_policy = local.ecs_tasks_trust

  tags = local.tags
}

resource "aws_iam_role_policy" "db_dump_task" {
  count = var.db_dump_enabled ? 1 : 0

  name = "dumps"
  role = aws_iam_role.db_dump_task[0].id
  policy = jsonencode({
    Version = "2012-10-17"
    Statement = [
      {
        Sid      = "WriteDumps"
        Effect   = "Allow"
        Action   = ["s3:PutObject"]
        Resource = ["${local.db_dump_bucket_arn}/*"]
      },
    ]
  })
}

resource "aws_ecs_task_definition" "db_dump" {
  count = var.db_dump_enabled ? 1 : 0

  family                   = local.db_dump_family
  requires_compatibilities = ["FARGATE"]
  network_mode             = "awsvpc"
  cpu                      = "1024"
  memory                   = "2048"
  execution_role_arn       = aws_iam_role.execution.arn
  task_role_arn            = aws_iam_role.db_dump_task[0].arn

  ephemeral_storage {
    size_in_gib = 50
  }

  runtime_platform {
    operating_system_family = "LINUX"
    cpu_architecture        = var.cpu_architecture
  }

  container_definitions = jsonencode([
    {
      name      = "db-dump"
      image     = local.db_dump_image
      essential = true
      # DUMP_PREFIX and DUMP_PUBLIC_KEY (a base64 PEM) come from the
      # workflow's overrides. A random AES key encrypts the dump; the public
      # key encrypts that key. Plaintext never leaves /tmp of this task.
      command = ["sh", "-c", join(" && ", [
        "set -eo pipefail",
        "umask 077",
        "case \"$DUMP_PREFIX\" in \"\"|*[!A-Za-z0-9/_-]*) echo \"bad DUMP_PREFIX\" >&2; exit 1 ;; esac",
        "apk add --no-cache --quiet aws-cli openssl",
        "cd /tmp",
        "printf '%s' \"$DUMP_PUBLIC_KEY\" | base64 -d > pub.pem",
        "openssl rand -hex 32 > key",
        "openssl pkeyutl -encrypt -pubin -inkey pub.pem -pkeyopt rsa_padding_mode:oaep -pkeyopt rsa_oaep_md:sha256 -in key -out key.enc",
        "pg_dump --format=custom --no-owner --no-privileges > dump",
        "echo \"dump: $(du -h dump | cut -f1)\"",
        "openssl enc -aes-256-cbc -pbkdf2 -iter 100000 -salt -pass file:key -in dump -out dump.enc",
        "rm -f dump key",
        "sha256sum key.enc dump.enc",
        "aws s3 cp --only-show-errors key.enc \"s3://$DUMP_BUCKET/$DUMP_PREFIX/key.enc\"",
        "aws s3 cp --only-show-errors dump.enc \"s3://$DUMP_BUCKET/$DUMP_PREFIX/dump.enc\"",
        "echo \"uploaded $DUMP_PREFIX\"",
      ])]
      environment = [
        { name = "PGHOST", value = local.database_host },
        { name = "PGPORT", value = tostring(local.database_port) },
        { name = "PGDATABASE", value = local.database_name_effective },
        { name = "PGSSLMODE", value = "require" },
        { name = "DUMP_BUCKET", value = local.db_dump_bucket_name },
        { name = "AWS_REGION", value = local.region },
      ]
      secrets = [
        { name = "PGUSER", valueFrom = "${local.database_secret_arn}:username::" },
        { name = "PGPASSWORD", valueFrom = "${local.database_secret_arn}:password::" },
      ]
      logConfiguration = {
        logDriver = "awslogs"
        options = {
          awslogs-group         = local.log_group_name
          awslogs-region        = local.region
          awslogs-stream-prefix = "db-dump"
        }
      }
    },
  ])

  tags = local.tags
}
