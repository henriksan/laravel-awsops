# The house rules checked against this root's own plan, mocked: no AWS
# credentials and nothing applied. The assertions read output.security_posture,
# which the module builds from the planned resources themselves.
# Run: composer install, then terraform init -backend=false && terraform test.

mock_provider "aws" {
  source = "../../vendor/henriksan/laravel-awsops/terraform/modules/laravel-fargate-app/tests/mocks"
}

mock_provider "aws" {
  alias  = "us_west_2"
  source = "../../vendor/henriksan/laravel-awsops/terraform/modules/laravel-fargate-app/tests/mocks"
}

variables {
  name              = "app"
  region            = "eu-west-1"
  domain_name       = "app.example.com"
  route53_zone_id   = "Z0123456789EXAMPLE"
  github_repository = "acme/app"
}

run "plans_one_nat_gateway" {
  command = plan

  assert {
    condition = (
      output.security_posture.nat.created_nat_gateways == 1 &&
      output.security_posture.nat.created_eips == 1 &&
      output.security_posture.nat.app_default_routes == 1
    )
    error_message = "The root plans exactly one NAT gateway, one Elastic IP and one app default route."
  }
}

run "plans_one_nat_in_max" {
  command = plan

  variables {
    infra_mode = "max"
  }

  assert {
    condition = (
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
    condition     = length(output.security_posture.buckets) > 0
    error_message = "The root's buckets are in the posture."
  }

  assert {
    condition = alltrue([for b in values(output.security_posture.buckets) : (
      b.block_public_acls && b.block_public_policy && b.ignore_public_acls && b.restrict_public_buckets &&
      b.denies_plain_http &&
      b.allow_statements == 0 &&
      !b.force_destroy
    )])
    error_message = "Every bucket blocks public access, denies plain HTTP, allows nothing and is never force-destroyed."
  }
}

run "storage_is_encrypted" {
  command = plan

  assert {
    condition     = length(output.security_posture.database.storage_encrypted) > 0 && alltrue(output.security_posture.database.storage_encrypted)
    error_message = "The database storage is encrypted."
  }

  assert {
    condition     = alltrue([for g in values(output.security_posture.valkey) : g.at_rest_encryption && g.transit_encryption])
    error_message = "Every Valkey group is encrypted at rest and in transit."
  }
}

run "database_is_not_public" {
  command = plan

  assert {
    condition = (
      length(output.security_posture.database.publicly_accessible) > 0 &&
      !anytrue(output.security_posture.database.publicly_accessible) &&
      length(output.security_posture.database.ingress_cidrs) == 0
    )
    error_message = "The database is not public and reachable from no CIDR."
  }
}

run "task_roles_are_least_privilege" {
  command = plan

  assert {
    condition = alltrue([
      for a in output.security_posture.iam.web_task_actions :
      a != "*" && a != "sts:AssumeRole" && !startswith(a, "secretsmanager:") && !startswith(a, "iam:")
    ])
    error_message = "The web task cannot assume roles, read secrets, touch IAM or use a wildcard action."
  }

  assert {
    condition = alltrue([
      for r in output.security_posture.iam.deploy_pass_role_resources :
      startswith(r, "arn:aws:iam::123456789012:role/${var.name}-")
    ])
    error_message = "The deploy role passes only this app's roles."
  }
}

run "dumps_stay_private" {
  command = plan

  variables {
    db_dump_enabled = true
  }

  assert {
    condition = (
      output.security_posture.buckets["_db_dumps"].block_public_acls &&
      output.security_posture.buckets["_db_dumps"].block_public_policy &&
      output.security_posture.buckets["_db_dumps"].ignore_public_acls &&
      output.security_posture.buckets["_db_dumps"].restrict_public_buckets &&
      output.security_posture.buckets["_db_dumps"].denies_plain_http
    )
    error_message = "The dumps bucket blocks public access and denies plain HTTP."
  }

  assert {
    condition     = output.security_posture.iam.db_dump_task_actions == tolist(["s3:PutObject"])
    error_message = "The dump task can only put objects."
  }
}
