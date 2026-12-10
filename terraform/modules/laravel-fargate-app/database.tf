# The database: Aurora PostgreSQL Serverless v2 (default), RDS PostgreSQL, or an
# existing database the module never manages. Terraform can never wipe a managed
# one: deletion protection, a final snapshot and prevent_destroy on every
# resource holding data, and no apply_immediately.

locals {
  aurora           = var.database_type == "aurora"
  rds              = var.database_type == "rds"
  managed_database = local.aurora || local.rds
  engine_major     = split(".", var.database_engine_version)[0]
}

resource "aws_db_subnet_group" "this" {
  count = local.managed_database ? 1 : 0

  name        = local.db_identifier
  description = "Data subnets of ${var.name}"
  subnet_ids  = local.data_subnet_ids

  tags = merge(local.tags, { Name = local.db_identifier })
}

# Aurora PostgreSQL Serverless v2

resource "aws_rds_cluster_parameter_group" "this" {
  count = local.aurora ? 1 : 0

  name        = "${local.db_identifier}-aurora-pg${local.engine_major}"
  family      = "aurora-postgresql${local.engine_major}"
  description = "TLS-only connections to ${var.name}"

  parameter {
    name         = "rds.force_ssl"
    value        = "1"
    apply_method = "pending-reboot"
  }

  tags = local.tags
}

resource "aws_rds_cluster" "this" {
  count = local.aurora ? 1 : 0

  cluster_identifier          = local.db_identifier
  engine                      = "aurora-postgresql"
  engine_mode                 = "provisioned"
  engine_version              = var.database_engine_version
  database_name               = var.database_name
  master_username             = var.database_username
  manage_master_user_password = true

  serverlessv2_scaling_configuration {
    min_capacity = local.aurora_min_acu
    max_capacity = local.aurora_max_acu
  }

  storage_encrypted         = true
  deletion_protection       = true
  skip_final_snapshot       = false
  final_snapshot_identifier = "${local.db_identifier}-final"
  copy_tags_to_snapshot     = true
  backup_retention_period   = var.database_backup_retention_days

  db_subnet_group_name            = aws_db_subnet_group.this[0].name
  vpc_security_group_ids          = [aws_security_group.data.id]
  db_cluster_parameter_group_name = aws_rds_cluster_parameter_group.this[0].name

  tags = merge(local.tags, { Name = local.db_identifier })

  lifecycle {
    prevent_destroy = true
  }
}

resource "aws_rds_cluster_instance" "writer" {
  count = local.aurora ? 1 : 0

  identifier          = local.db_writer_identifier
  cluster_identifier  = aws_rds_cluster.this[0].id
  engine              = aws_rds_cluster.this[0].engine
  engine_version      = aws_rds_cluster.this[0].engine_version
  instance_class      = "db.serverless"
  publicly_accessible = false

  tags = merge(local.tags, { Name = local.db_writer_identifier })

  lifecycle {
    prevent_destroy = true
  }
}

# The reader holds no data of its own; modes switch it on and off.
resource "aws_rds_cluster_instance" "reader" {
  count = local.aurora && local.aurora_reader ? 1 : 0

  identifier          = local.db_reader_identifier
  cluster_identifier  = aws_rds_cluster.this[0].id
  engine              = aws_rds_cluster.this[0].engine
  engine_version      = aws_rds_cluster.this[0].engine_version
  instance_class      = "db.serverless"
  publicly_accessible = false

  tags = merge(local.tags, { Name = local.db_reader_identifier })

  depends_on = [aws_rds_cluster_instance.writer]
}

# RDS PostgreSQL

resource "aws_db_parameter_group" "this" {
  count = local.rds ? 1 : 0

  name        = "${local.db_identifier}-pg${local.engine_major}"
  family      = "postgres${local.engine_major}"
  description = "TLS-only connections to ${var.name}"

  parameter {
    name  = "rds.force_ssl"
    value = "1"
  }

  tags = local.tags
}

resource "aws_db_instance" "this" {
  count = local.rds ? 1 : 0

  identifier     = local.db_identifier
  engine         = "postgres"
  engine_version = var.database_engine_version
  instance_class = local.rds_instance_class
  multi_az       = local.rds_multi_az

  allocated_storage     = var.rds_allocated_storage
  max_allocated_storage = var.rds_max_allocated_storage
  storage_type          = "gp3"
  storage_encrypted     = true

  publicly_accessible       = false
  deletion_protection       = true
  skip_final_snapshot       = false
  final_snapshot_identifier = "${local.db_identifier}-final"
  copy_tags_to_snapshot     = true
  backup_retention_period   = var.database_backup_retention_days

  db_name                     = var.database_name
  username                    = var.database_username
  manage_master_user_password = true

  db_subnet_group_name   = aws_db_subnet_group.this[0].name
  vpc_security_group_ids = [aws_security_group.data.id]
  parameter_group_name   = aws_db_parameter_group.this[0].name

  auto_minor_version_upgrade = true

  tags = merge(local.tags, { Name = local.db_identifier })

  lifecycle {
    prevent_destroy = true
  }
}

locals {
  database_host = (
    local.aurora ? aws_rds_cluster.this[0].endpoint :
    local.rds ? aws_db_instance.this[0].address :
    try(var.existing_database.host, null)
  )
  database_port = (
    local.aurora ? 5432 :
    local.rds ? 5432 :
    try(var.existing_database.port, null)
  )
  database_name_effective = local.managed_database ? var.database_name : try(var.existing_database.name, null)

  # The RDS-managed master secret (unknown at plan); null for an existing database without one.
  database_secret_arn = (
    local.aurora ? aws_rds_cluster.this[0].master_user_secret[0].secret_arn :
    local.rds ? aws_db_instance.this[0].master_user_secret[0].secret_arn :
    try(var.existing_database.secret_arn, null)
  )

  # Aurora cluster of the app (created or existing) for console reads; null otherwise.
  aurora_cluster_id = (
    local.aurora ? local.db_identifier :
    var.database_type == "existing" ? try(var.existing_database.aurora_cluster_identifier, null) :
    null
  )

  # Database ARNs built from names (D5).
  rds_arn_prefix = "arn:${local.partition}:rds:${local.region}:${local.account_id}"
  database_arns = (
    local.rds ? ["${local.rds_arn_prefix}:db:${local.db_identifier}"] :
    local.aurora_cluster_id != null ? [
      "${local.rds_arn_prefix}:cluster:${local.aurora_cluster_id}",
      "${local.rds_arn_prefix}:db:${local.aurora_cluster_id}-*",
    ] : []
  )
}
