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

# S3

run "buckets_are_private_and_encrypted" {
  command = plan

  variables {
    s3_buckets = {
      files   = {}
      backups = { versioning = true, expiration_days = 30 }
    }
  }

  assert {
    condition = alltrue([for k in ["files", "backups"] : (
      aws_s3_bucket_public_access_block.this[k].block_public_acls &&
      aws_s3_bucket_public_access_block.this[k].block_public_policy &&
      aws_s3_bucket_public_access_block.this[k].ignore_public_acls &&
      aws_s3_bucket_public_access_block.this[k].restrict_public_buckets
    )])
    error_message = "Every bucket blocks all public access."
  }

  assert {
    condition     = alltrue([for k in ["files", "backups"] : one([for r in aws_s3_bucket_ownership_controls.this[k].rule : r.object_ownership]) == "BucketOwnerEnforced"])
    error_message = "Every bucket disables ACLs (BucketOwnerEnforced)."
  }

  assert {
    condition = alltrue([for k in ["files", "backups"] : one(flatten([
      for r in aws_s3_bucket_server_side_encryption_configuration.this[k].rule : [for d in r.apply_server_side_encryption_by_default : d.sse_algorithm]
    ])) == "AES256"])
    error_message = "Every bucket encrypts with AES256."
  }

  assert {
    condition     = aws_s3_bucket.this["files"].bucket == "shop-files-123456789012"
    error_message = "Bucket names are <name>-<key>-<account id>."
  }

  assert {
    condition     = alltrue([for k in ["files", "backups"] : aws_s3_bucket.this[k].force_destroy == false])
    error_message = "No bucket is force-destroyed."
  }

  assert {
    condition     = length(aws_s3_bucket_versioning.this) == 1 && one([for v in aws_s3_bucket_versioning.this["backups"].versioning_configuration : v.status]) == "Enabled"
    error_message = "Only the backups bucket is versioned."
  }
}

run "buckets_refuse_plain_http" {
  command = plan

  variables {
    s3_buckets = { files = {} }
  }

  assert {
    condition = (
      length(jsondecode(aws_s3_bucket_policy.this["files"].policy).Statement) == 1 &&
      jsondecode(aws_s3_bucket_policy.this["files"].policy).Statement[0].Effect == "Deny" &&
      jsondecode(aws_s3_bucket_policy.this["files"].policy).Statement[0].Condition.Bool["aws:SecureTransport"] == "false"
    )
    error_message = "The bucket policy is one Deny on insecure transport."
  }

  assert {
    condition     = jsondecode(aws_s3_bucket_policy.this["files"].policy).Statement[0].Resource == ["arn:aws:s3:::shop-files-123456789012", "arn:aws:s3:::shop-files-123456789012/*"]
    error_message = "The deny covers the bucket and every object, by constructed ARN."
  }

  assert {
    condition     = length([for s in jsondecode(aws_s3_bucket_policy.this["files"].policy).Statement : s if s.Effect == "Allow"]) == 0
    error_message = "The bucket policy allows nothing."
  }
}

run "no_buckets_by_default" {
  command = plan

  assert {
    condition     = length(aws_s3_bucket.this) == 0
    error_message = "No bucket unless asked for."
  }
}

run "rejects_bad_bucket_key" {
  command = plan

  variables {
    s3_buckets = { "Files_1" = {} }
  }

  expect_failures = [var.s3_buckets]
}

# Database

run "aurora_is_encrypted_private_and_kept" {
  command = plan

  assert {
    condition = (
      aws_rds_cluster.this[0].storage_encrypted == true &&
      aws_rds_cluster.this[0].deletion_protection == true &&
      aws_rds_cluster.this[0].skip_final_snapshot == false &&
      aws_rds_cluster.this[0].final_snapshot_identifier == "shop-final" &&
      aws_rds_cluster.this[0].manage_master_user_password == true
    )
    error_message = "Aurora is encrypted, protected, snapshotted on delete and keeps its password in Secrets Manager."
  }

  assert {
    condition     = aws_rds_cluster.this[0].engine == "aurora-postgresql" && aws_rds_cluster.this[0].engine_mode == "provisioned"
    error_message = "Aurora PostgreSQL in provisioned mode (Serverless v2)."
  }

  assert {
    condition     = aws_rds_cluster.this[0].serverlessv2_scaling_configuration[0].min_capacity == 0.5 && aws_rds_cluster.this[0].serverlessv2_scaling_configuration[0].max_capacity == 4
    error_message = "Minimal mode scales 0.5-4 ACU."
  }

  assert {
    condition     = aws_rds_cluster_instance.writer[0].publicly_accessible == false && aws_rds_cluster_instance.writer[0].instance_class == "db.serverless"
    error_message = "The writer is a private serverless instance."
  }

  assert {
    condition     = [for p in aws_rds_cluster_parameter_group.this[0].parameter : p.value if p.name == "rds.force_ssl"] == ["1"]
    error_message = "Aurora forces TLS."
  }

  assert {
    condition     = length(aws_rds_cluster_instance.reader) == 0
    error_message = "No reader in minimal mode."
  }
}

run "aurora_reader_in_max" {
  command = plan

  variables {
    infra_mode = "max"
  }

  assert {
    condition     = length(aws_rds_cluster_instance.reader) == 1 && aws_rds_cluster_instance.reader[0].publicly_accessible == false
    error_message = "Max mode adds a private reader."
  }

  assert {
    condition     = aws_rds_cluster.this[0].serverlessv2_scaling_configuration[0].max_capacity == 256
    error_message = "Max mode scales to 256 ACU."
  }
}

run "rds_is_encrypted_private_and_kept" {
  command = plan

  variables {
    database_type = "rds"
  }

  assert {
    condition     = length(aws_rds_cluster.this) == 0
    error_message = "No Aurora cluster with rds."
  }

  assert {
    condition = (
      aws_db_instance.this[0].storage_encrypted == true &&
      aws_db_instance.this[0].publicly_accessible == false &&
      aws_db_instance.this[0].deletion_protection == true &&
      aws_db_instance.this[0].skip_final_snapshot == false &&
      aws_db_instance.this[0].manage_master_user_password == true
    )
    error_message = "RDS is encrypted, private, protected, snapshotted on delete and keeps its password in Secrets Manager."
  }

  assert {
    condition     = aws_db_instance.this[0].instance_class == "db.t4g.micro" && aws_db_instance.this[0].multi_az == false
    error_message = "Minimal mode: db.t4g.micro, single AZ."
  }

  assert {
    condition     = [for p in aws_db_parameter_group.this[0].parameter : p.value if p.name == "rds.force_ssl"] == ["1"]
    error_message = "RDS forces TLS."
  }
}

run "rds_multi_az_in_production" {
  command = plan

  variables {
    database_type = "rds"
    infra_mode    = "production"
  }

  assert {
    condition     = aws_db_instance.this[0].multi_az == true && aws_db_instance.this[0].instance_class == "db.r7g.large"
    error_message = "Production mode: db.r7g.large, Multi-AZ."
  }
}

run "existing_database_is_never_managed" {
  command = plan

  variables {
    database_type     = "existing"
    existing_database = { host = "db.internal.example", name = "shop" }
  }

  assert {
    condition = (
      length(aws_rds_cluster.this) == 0 &&
      length(aws_rds_cluster_instance.writer) == 0 &&
      length(aws_rds_cluster_instance.reader) == 0 &&
      length(aws_db_instance.this) == 0 &&
      length(aws_db_subnet_group.this) == 0 &&
      length(aws_rds_cluster_parameter_group.this) == 0 &&
      length(aws_db_parameter_group.this) == 0
    )
    error_message = "An existing database is never managed."
  }

  assert {
    condition     = output.database_endpoint == "db.internal.example" && output.database_port == 5432
    error_message = "The outputs point at the existing database."
  }
}

run "rejects_existing_without_details" {
  command = plan

  variables {
    database_type = "existing"
  }

  expect_failures = [var.existing_database]
}

run "rejects_an_unknown_database_type" {
  command = plan

  variables {
    database_type = "mysql"
  }

  expect_failures = [var.database_type]
}

# Valkey

run "valkey_cache_encrypted_queue_off" {
  command = plan

  assert {
    condition = (
      tobool(aws_elasticache_replication_group.cache[0].at_rest_encryption_enabled) &&
      tobool(aws_elasticache_replication_group.cache[0].transit_encryption_enabled)
    )
    error_message = "The cache is encrypted at rest and in transit."
  }

  assert {
    condition = (
      aws_elasticache_replication_group.cache[0].engine == "valkey" &&
      aws_elasticache_replication_group.cache[0].num_cache_clusters == 1 &&
      aws_elasticache_replication_group.cache[0].automatic_failover_enabled == false
    )
    error_message = "Minimal mode: one Valkey node, no failover."
  }

  assert {
    condition     = [for p in aws_elasticache_parameter_group.this[0].parameter : p.value if p.name == "maxmemory-policy"] == ["noeviction"]
    error_message = "Valkey never evicts."
  }

  assert {
    condition     = length(aws_elasticache_replication_group.queue) == 0 && output.valkey_queue_endpoint == null
    error_message = "No queue group by default."
  }
}

run "valkey_queue_when_enabled" {
  command = plan

  variables {
    valkey_queue_enabled = true
    infra_mode           = "production"
  }

  assert {
    condition = (
      length(aws_elasticache_replication_group.queue) == 1 &&
      tobool(aws_elasticache_replication_group.queue[0].at_rest_encryption_enabled) &&
      tobool(aws_elasticache_replication_group.queue[0].transit_encryption_enabled)
    )
    error_message = "The queue group is encrypted at rest and in transit."
  }

  assert {
    condition = (
      aws_elasticache_replication_group.queue[0].num_cache_clusters == 2 &&
      aws_elasticache_replication_group.queue[0].automatic_failover_enabled == true &&
      aws_elasticache_replication_group.queue[0].multi_az_enabled == true &&
      aws_elasticache_replication_group.queue[0].node_type == "cache.r7g.large"
    )
    error_message = "Production mode: a replica with failover across AZs on cache.r7g.large."
  }
}

run "valkey_off" {
  command = plan

  variables {
    valkey_cache_enabled = false
  }

  assert {
    condition = (
      length(aws_elasticache_replication_group.cache) == 0 &&
      length(aws_elasticache_replication_group.queue) == 0 &&
      length(aws_elasticache_subnet_group.this) == 0
    )
    error_message = "No Valkey at all."
  }
}

# The app secret

run "secret_created_without_value" {
  command = plan

  assert {
    condition = (
      length(aws_secretsmanager_secret.app) == 1 &&
      aws_secretsmanager_secret.app[0].name == "shop/app" &&
      aws_secretsmanager_secret.app[0].recovery_window_in_days == 30
    )
    error_message = "One empty secret <name>/app with a 30-day recovery window."
  }
}

run "existing_secret_referenced" {
  command = plan

  variables {
    secret_arn = "arn:aws:secretsmanager:eu-west-1:123456789012:secret:shop/app-AbCdEf"
  }

  assert {
    condition     = length(aws_secretsmanager_secret.app) == 0 && output.app_secret_arn == "arn:aws:secretsmanager:eu-west-1:123456789012:secret:shop/app-AbCdEf"
    error_message = "A referenced secret is used, not created."
  }
}

run "rejects_bad_secret_keys" {
  command = plan

  variables {
    secret_keys = ["app_key"]
  }

  expect_failures = [var.secret_keys]
}
