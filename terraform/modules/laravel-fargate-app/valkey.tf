# Valkey: an encrypted cache and an optional separate queue replication group in
# the data tier. No auth token: access is limited to the app security group and
# every connection is TLS.

locals {
  valkey_enabled = var.valkey_cache_enabled || var.valkey_queue_enabled
  valkey_major   = split(".", var.valkey_engine_version)[0]

  valkey_group_arn_prefix = "arn:${local.partition}:elasticache:${local.region}:${local.account_id}:replicationgroup:"
  valkey_group_arns = concat(
    var.valkey_cache_enabled ? ["${local.valkey_group_arn_prefix}${local.cache_group_id}"] : [],
    var.valkey_queue_enabled ? ["${local.valkey_group_arn_prefix}${local.queue_group_id}"] : [],
  )
}

resource "aws_elasticache_subnet_group" "this" {
  count = local.valkey_enabled ? 1 : 0

  name        = "${var.name}-valkey"
  description = "Data subnets of ${var.name}"
  subnet_ids  = local.data_subnet_ids

  tags = local.tags
}

# Queues must never lose jobs to eviction.
resource "aws_elasticache_parameter_group" "this" {
  count = local.valkey_enabled ? 1 : 0

  name        = "${var.name}-valkey${local.valkey_major}"
  family      = "valkey${local.valkey_major}"
  description = "Valkey settings of ${var.name}"

  parameter {
    name  = "maxmemory-policy"
    value = "noeviction"
  }

  tags = local.tags
}

resource "aws_elasticache_replication_group" "cache" {
  count = var.valkey_cache_enabled ? 1 : 0

  replication_group_id = local.cache_group_id
  description          = "Cache of ${var.name}"
  engine               = "valkey"
  engine_version       = var.valkey_engine_version
  node_type            = local.redis_node_type
  port                 = 6379

  num_cache_clusters         = 1 + local.redis_replicas
  automatic_failover_enabled = local.redis_replicas > 0
  multi_az_enabled           = local.redis_replicas > 0

  at_rest_encryption_enabled = true
  transit_encryption_enabled = true

  subnet_group_name    = aws_elasticache_subnet_group.this[0].name
  parameter_group_name = aws_elasticache_parameter_group.this[0].name
  security_group_ids   = [aws_security_group.data.id]

  apply_immediately = true

  tags = merge(local.tags, { Name = local.cache_group_id })
}

resource "aws_elasticache_replication_group" "queue" {
  count = var.valkey_queue_enabled ? 1 : 0

  replication_group_id = local.queue_group_id
  description          = "Queues of ${var.name}"
  engine               = "valkey"
  engine_version       = var.valkey_engine_version
  node_type            = local.redis_queue_node_type
  port                 = 6379

  num_cache_clusters         = 1 + local.redis_queue_replicas
  automatic_failover_enabled = local.redis_queue_replicas > 0
  multi_az_enabled           = local.redis_queue_replicas > 0

  at_rest_encryption_enabled = true
  transit_encryption_enabled = true

  subnet_group_name    = aws_elasticache_subnet_group.this[0].name
  parameter_group_name = aws_elasticache_parameter_group.this[0].name
  security_group_ids   = [aws_security_group.data.id]

  apply_immediately = true

  tags = merge(local.tags, { Name = local.queue_group_id })
}
