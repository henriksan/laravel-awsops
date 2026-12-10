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

# The compliant pair: an available public NAT in the VPC without secondary IPs,
# and app route tables whose default route goes to it (next to an S3 endpoint
# route). Ignored on the create path, where these data sources have no instances.

override_data {
  target = data.aws_nat_gateway.existing
  values = {
    id                       = "nat-0abc1234"
    vpc_id                   = "vpc-0123"
    state                    = "available"
    connectivity_type        = "public"
    public_ip                = "203.0.113.10"
    secondary_allocation_ids = []
    availability_mode        = "zonal"
  }
}

override_data {
  target = data.aws_route_table.existing_app
  values = {
    vpc_id = "vpc-0123"
    routes = [
      {
        cidr_block                 = "0.0.0.0/0"
        ipv6_cidr_block            = ""
        destination_prefix_list_id = ""
        carrier_gateway_id         = ""
        core_network_arn           = ""
        egress_only_gateway_id     = ""
        gateway_id                 = ""
        instance_id                = ""
        local_gateway_id           = ""
        nat_gateway_id             = "nat-0abc1234"
        network_interface_id       = ""
        odb_network_arn            = ""
        transit_gateway_id         = ""
        vpc_endpoint_id            = ""
        vpc_peering_connection_id  = ""
      },
      {
        cidr_block                 = ""
        ipv6_cidr_block            = ""
        destination_prefix_list_id = "pl-0s3"
        carrier_gateway_id         = ""
        core_network_arn           = ""
        egress_only_gateway_id     = ""
        gateway_id                 = ""
        instance_id                = ""
        local_gateway_id           = ""
        nat_gateway_id             = ""
        network_interface_id       = ""
        odb_network_arn            = ""
        transit_gateway_id         = ""
        vpc_endpoint_id            = "vpce-0s3"
        vpc_peering_connection_id  = ""
      },
    ]
  }
}

# posture_mirrors_the_resources: default Aurora, the cache, one bucket.

run "posture_mirrors_the_resources" {
  command = plan

  assert {
    condition = alltrue([for f in ["block_public_acls", "block_public_policy", "ignore_public_acls", "restrict_public_buckets"] :
      output.security_posture.buckets["files"][f] == aws_s3_bucket_public_access_block.this["files"][f] &&
      output.security_posture.buckets["files"][f] == true
    ])
    error_message = "The bucket's four public-access flags mirror the resource and are all on."
  }

  assert {
    condition = (
      output.security_posture.buckets["files"].object_ownership == "BucketOwnerEnforced" &&
      jsonencode(output.security_posture.buckets["files"].sse_algorithms) == jsonencode(["AES256"]) &&
      output.security_posture.buckets["files"].denies_plain_http == true &&
      output.security_posture.buckets["files"].allow_statements == 0 &&
      output.security_posture.buckets["files"].force_destroy == false
    )
    error_message = "The bucket enforces owner, encrypts with AES256, denies plain HTTP, allows nothing and is never force-destroyed."
  }

  assert {
    condition = (
      jsonencode(output.security_posture.database.storage_encrypted) == jsonencode([aws_rds_cluster.this[0].storage_encrypted]) &&
      jsonencode(output.security_posture.database.storage_encrypted) == jsonencode([true])
    )
    error_message = "The Aurora cluster's storage is encrypted, read from the resource."
  }

  assert {
    condition = (
      jsonencode(output.security_posture.database.publicly_accessible) == jsonencode([false]) &&
      jsonencode(output.security_posture.database.deletion_protection) == jsonencode([true]) &&
      jsonencode(output.security_posture.database.skip_final_snapshot) == jsonencode([false]) &&
      length(output.security_posture.database.ingress_cidrs) == 0
    )
    error_message = "The database is not public, protected from deletion, snapshotted at the end and reachable from no CIDR."
  }

  assert {
    condition     = jsonencode(output.security_posture.valkey) == jsonencode({ cache = { at_rest_encryption = true, transit_encryption = true } })
    error_message = "The cache is encrypted at rest and in transit."
  }

  assert {
    condition     = output.security_posture.ecr.scan_on_push == true && output.security_posture.ecr.encryption_type == "AES256"
    error_message = "ECR scans on push and encrypts."
  }

  assert {
    condition     = output.security_posture.iam.web_task_actions == sort(distinct(flatten([for s in jsondecode(aws_iam_role_policy.web_task.policy).Statement : s.Action])))
    error_message = "The web task actions are read from its policy."
  }
}

run "posture_nat_on_the_create_path" {
  command = plan

  assert {
    condition = (
      output.security_posture.nat.created_nat_gateways == 1 &&
      output.security_posture.nat.created_eips == 1 &&
      output.security_posture.nat.app_default_routes == 1 &&
      length(output.security_posture.nat.egress_nat_gateway_ids) == 1 &&
      output.security_posture.nat.verified_existing_app_route_tables == 0
    )
    error_message = "Create path: one NAT, one EIP, one app default route, nothing verified."
  }
}

run "posture_nat_on_the_existing_path" {
  command = plan

  variables {
    existing_vpc = {
      vpc_id             = "vpc-0123"
      public_subnet_ids  = ["subnet-a", "subnet-b"]
      private_subnet_ids = ["subnet-c", "subnet-d"]
      nat_gateway_id     = "nat-0abc1234"
    }
  }

  assert {
    condition = (
      output.security_posture.nat.created_nat_gateways == 0 &&
      output.security_posture.nat.created_eips == 0 &&
      output.security_posture.nat.app_default_routes == 0 &&
      jsonencode(output.security_posture.nat.egress_nat_gateway_ids) == jsonencode(["nat-0abc1234"]) &&
      output.security_posture.nat.verified_existing_app_route_tables == 2
    )
    error_message = "Existing path: nothing created, the one verified NAT, both app route tables verified."
  }
}

run "posture_follows_rds" {
  command = plan

  variables {
    database_type = "rds"
  }

  assert {
    condition = (
      jsonencode(output.security_posture.database.storage_encrypted) == jsonencode([true]) &&
      jsonencode(output.security_posture.database.publicly_accessible) == jsonencode([false]) &&
      jsonencode(output.security_posture.database.deletion_protection) == jsonencode([true])
    )
    error_message = "RDS: encrypted, not public, protected from deletion."
  }
}

run "posture_follows_the_aurora_reader" {
  command = plan

  variables {
    infra_mode = "max"
  }

  assert {
    condition     = jsonencode(output.security_posture.database.publicly_accessible) == jsonencode([false, false])
    error_message = "Aurora writer and reader are both not public."
  }
}

run "posture_follows_an_existing_database" {
  command = plan

  variables {
    database_type     = "existing"
    existing_database = { host = "db.example", name = "shop" }
  }

  assert {
    condition = (
      output.security_posture.database.managed == false &&
      length(output.security_posture.database.storage_encrypted) == 0 &&
      length(output.security_posture.database.publicly_accessible) == 0
    )
    error_message = "An existing database: nothing managed, nothing to report."
  }
}

run "posture_follows_the_queue_group" {
  command = plan

  variables {
    valkey_queue_enabled = true
  }

  assert {
    condition = (
      sort(keys(output.security_posture.valkey)) == tolist(["cache", "queue"]) &&
      alltrue([for g in values(output.security_posture.valkey) : g.at_rest_encryption && g.transit_encryption])
    )
    error_message = "Both Valkey groups are reported and encrypted."
  }
}

run "posture_without_the_read_role" {
  command = plan

  variables {
    console_read_role_enabled = false
  }

  assert {
    condition = (
      length(output.security_posture.iam.console_read_actions) == 0 &&
      !contains(output.security_posture.iam.ops_task_actions, "sts:AssumeRole")
    )
    error_message = "Without the read role: no console actions, and the ops task assumes nothing."
  }
}

run "posture_with_the_read_role" {
  command = plan

  assert {
    condition = (
      length(output.security_posture.iam.console_read_actions) > 0 &&
      contains(output.security_posture.iam.ops_task_actions, "sts:AssumeRole") &&
      !contains(output.security_posture.iam.web_task_actions, "sts:AssumeRole")
    )
    error_message = "With the read role: console actions, the ops task may assume it, the web task may not."
  }

  assert {
    condition = jsonencode(output.security_posture.iam.deploy_pass_role_resources) == jsonencode(sort([
      "arn:aws:iam::123456789012:role/shop-execution",
      "arn:aws:iam::123456789012:role/shop-ops-task",
      "arn:aws:iam::123456789012:role/shop-web-task",
    ]))
    error_message = "The deploy role passes only this app's roles."
  }
}

run "posture_without_github" {
  command = plan

  variables {
    github_repository = null
  }

  assert {
    condition     = length(output.security_posture.iam.deploy_pass_role_resources) == 0
    error_message = "No deploy role, nothing passed."
  }
}
