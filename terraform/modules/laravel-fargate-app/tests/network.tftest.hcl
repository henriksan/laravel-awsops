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

run "one_nat_in_minimal" {
  command = plan

  variables {
    infra_mode = "minimal"
  }

  assert {
    condition     = length(aws_nat_gateway.main) == 1 && length(aws_eip.nat) == 1 && aws_eip.nat[0].domain == "vpc"
    error_message = "minimal: exactly one NAT gateway with one VPC Elastic IP."
  }

  assert {
    condition     = length(aws_route.app_nat) == 1 && length(aws_route_table.app) == 1
    error_message = "minimal: one app route table with one default route to the NAT."
  }

  assert {
    condition     = length(output.nat_gateway_ids) == 1
    error_message = "minimal: nat_gateway_ids must hold exactly one id."
  }

  assert {
    condition     = length(data.aws_nat_gateway.existing) == 0 && length(data.aws_route_table.existing_app) == 0
    error_message = "minimal: the existing-VPC checks must not run when the module creates the VPC."
  }
}

run "one_nat_in_normal" {
  command = plan

  variables {
    infra_mode = "normal"
  }

  assert {
    condition     = length(aws_nat_gateway.main) == 1 && length(aws_eip.nat) == 1 && aws_eip.nat[0].domain == "vpc"
    error_message = "normal: exactly one NAT gateway with one VPC Elastic IP."
  }

  assert {
    condition     = length(aws_route.app_nat) == 1 && length(aws_route_table.app) == 1
    error_message = "normal: one app route table with one default route to the NAT."
  }

  assert {
    condition     = length(output.nat_gateway_ids) == 1
    error_message = "normal: nat_gateway_ids must hold exactly one id."
  }

  assert {
    condition     = length(data.aws_nat_gateway.existing) == 0 && length(data.aws_route_table.existing_app) == 0
    error_message = "normal: the existing-VPC checks must not run when the module creates the VPC."
  }
}

run "one_nat_in_baseline" {
  command = plan

  variables {
    infra_mode = "baseline"
  }

  assert {
    condition     = length(aws_nat_gateway.main) == 1 && length(aws_eip.nat) == 1 && aws_eip.nat[0].domain == "vpc"
    error_message = "baseline: exactly one NAT gateway with one VPC Elastic IP."
  }

  assert {
    condition     = length(aws_route.app_nat) == 1 && length(aws_route_table.app) == 1
    error_message = "baseline: one app route table with one default route to the NAT."
  }

  assert {
    condition     = length(output.nat_gateway_ids) == 1
    error_message = "baseline: nat_gateway_ids must hold exactly one id."
  }

  assert {
    condition     = length(data.aws_nat_gateway.existing) == 0 && length(data.aws_route_table.existing_app) == 0
    error_message = "baseline: the existing-VPC checks must not run when the module creates the VPC."
  }
}

run "one_nat_in_production" {
  command = plan

  variables {
    infra_mode = "production"
  }

  assert {
    condition     = length(aws_nat_gateway.main) == 1 && length(aws_eip.nat) == 1 && aws_eip.nat[0].domain == "vpc"
    error_message = "production: exactly one NAT gateway with one VPC Elastic IP."
  }

  assert {
    condition     = length(aws_route.app_nat) == 1 && length(aws_route_table.app) == 1
    error_message = "production: one app route table with one default route to the NAT."
  }

  assert {
    condition     = length(output.nat_gateway_ids) == 1
    error_message = "production: nat_gateway_ids must hold exactly one id."
  }

  assert {
    condition     = length(data.aws_nat_gateway.existing) == 0 && length(data.aws_route_table.existing_app) == 0
    error_message = "production: the existing-VPC checks must not run when the module creates the VPC."
  }
}

run "one_nat_in_max" {
  command = plan

  variables {
    infra_mode = "max"
  }

  assert {
    condition     = length(aws_nat_gateway.main) == 1 && length(aws_eip.nat) == 1 && aws_eip.nat[0].domain == "vpc"
    error_message = "max: exactly one NAT gateway with one VPC Elastic IP."
  }

  assert {
    condition     = length(aws_route.app_nat) == 1 && length(aws_route_table.app) == 1
    error_message = "max: one app route table with one default route to the NAT."
  }

  assert {
    condition     = length(output.nat_gateway_ids) == 1
    error_message = "max: nat_gateway_ids must hold exactly one id."
  }

  assert {
    condition     = length(data.aws_nat_gateway.existing) == 0 && length(data.aws_route_table.existing_app) == 0
    error_message = "max: the existing-VPC checks must not run when the module creates the VPC."
  }
}

run "three_az_three_tiers" {
  command = plan

  assert {
    condition     = length(aws_subnet.public) == 3 && length(aws_subnet.app) == 3 && length(aws_subnet.data) == 3
    error_message = "Each tier needs three subnets."
  }

  assert {
    condition = (
      aws_subnet.public[0].cidr_block == "10.0.0.0/24" &&
      aws_subnet.app[1].cidr_block == "10.0.11.0/24" &&
      aws_subnet.data[2].cidr_block == "10.0.22.0/24"
    )
    error_message = "Subnet CIDRs must be carved as public 0-2, app 10-12, data 20-22."
  }

  assert {
    condition = alltrue([
      for tier in [aws_subnet.public, aws_subnet.app, aws_subnet.data] :
      jsonencode([for s in tier : s.availability_zone]) == jsonencode(["eu-west-1a", "eu-west-1b", "eu-west-1c"])
    ])
    error_message = "Every tier must span the three available AZs in order."
  }

  assert {
    condition = alltrue([
      for s in concat(aws_subnet.public, aws_subnet.app, aws_subnet.data) : s.map_public_ip_on_launch == false
    ])
    error_message = "No subnet may assign public IPs on launch."
  }
}

run "existing_vpc_egresses_through_its_one_nat" {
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
    condition     = length(aws_vpc.this) == 0 && length(aws_nat_gateway.main) == 0 && length(aws_eip.nat) == 0 && length(aws_route.app_nat) == 0
    error_message = "An existing VPC gets no VPC, NAT, EIP or route from the module."
  }

  assert {
    condition     = length(output.nat_gateway_ids) == 1 && output.nat_gateway_ids[0] == "nat-0abc1234"
    error_message = "nat_gateway_ids must be the verified existing NAT."
  }

  assert {
    condition     = output.nat_public_ip == "203.0.113.10"
    error_message = "The static egress IP must be read from the verified NAT."
  }

  assert {
    condition     = jsonencode(keys(data.aws_route_table.existing_app)) == jsonencode(["subnet-c", "subnet-d"])
    error_message = "Every app subnet's route table must be verified."
  }

  assert {
    condition     = aws_security_group.app.vpc_id == "vpc-0123" && output.vpc_id == "vpc-0123"
    error_message = "Security groups must be created in the existing VPC."
  }

  assert {
    condition     = jsonencode(output.private_subnet_ids) == jsonencode(["subnet-c", "subnet-d"])
    error_message = "Tasks run in the verified app subnets."
  }
}

run "accepts_a_nat_with_an_empty_availability_mode" {
  command = plan

  variables {
    existing_vpc = {
      vpc_id             = "vpc-0123"
      public_subnet_ids  = ["subnet-a", "subnet-b"]
      private_subnet_ids = ["subnet-c", "subnet-d"]
      nat_gateway_id     = "nat-0abc1234"
    }
  }

  override_data {
    target = data.aws_nat_gateway.existing
    values = {
      id                       = "nat-0abc1234"
      vpc_id                   = "vpc-0123"
      state                    = "available"
      connectivity_type        = "public"
      public_ip                = "203.0.113.10"
      secondary_allocation_ids = []
      availability_mode        = ""
    }
  }

  assert {
    condition     = output.nat_public_ip == "203.0.113.10"
    error_message = "A zonal NAT whose availability_mode is empty must be accepted."
  }
}

run "accepts_a_nat_with_a_null_availability_mode" {
  command = plan

  variables {
    existing_vpc = {
      vpc_id             = "vpc-0123"
      public_subnet_ids  = ["subnet-a", "subnet-b"]
      private_subnet_ids = ["subnet-c", "subnet-d"]
      nat_gateway_id     = "nat-0abc1234"
    }
  }

  override_data {
    target = data.aws_nat_gateway.existing
    values = {
      id                       = "nat-0abc1234"
      vpc_id                   = "vpc-0123"
      state                    = "available"
      connectivity_type        = "public"
      public_ip                = "203.0.113.10"
      secondary_allocation_ids = []
      availability_mode        = null
    }
  }

  assert {
    condition     = output.nat_public_ip == "203.0.113.10"
    error_message = "A zonal NAT whose availability_mode is null must be accepted."
  }
}

run "existing_vpc_data_defaults_to_private" {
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
    condition     = jsonencode(output.data_subnet_ids) == jsonencode(["subnet-c", "subnet-d"])
    error_message = "Without data_subnet_ids the data tier uses the app subnets."
  }
}

run "rejects_existing_vpc_without_a_nat_gateway" {
  command = plan

  variables {
    existing_vpc = {
      vpc_id             = "vpc-0123"
      public_subnet_ids  = ["subnet-a", "subnet-b"]
      private_subnet_ids = ["subnet-c", "subnet-d"]
    }
  }

  expect_failures = [var.existing_vpc]
}

run "rejects_a_malformed_nat_gateway_id" {
  command = plan

  variables {
    existing_vpc = {
      vpc_id             = "vpc-0123"
      public_subnet_ids  = ["subnet-a", "subnet-b"]
      private_subnet_ids = ["subnet-c", "subnet-d"]
      nat_gateway_id     = "igw-0abc1234"
    }
  }

  expect_failures = [var.existing_vpc]
}

run "rejects_existing_vpc_with_one_private_subnet" {
  command = plan

  variables {
    existing_vpc = {
      vpc_id             = "vpc-0123"
      public_subnet_ids  = ["subnet-a", "subnet-b"]
      private_subnet_ids = ["subnet-c"]
      nat_gateway_id     = "nat-0abc1234"
    }
  }

  expect_failures = [var.existing_vpc]
}

run "rejects_a_nat_in_another_vpc" {
  command = plan

  variables {
    existing_vpc = {
      vpc_id             = "vpc-0123"
      public_subnet_ids  = ["subnet-a", "subnet-b"]
      private_subnet_ids = ["subnet-c", "subnet-d"]
      nat_gateway_id     = "nat-0abc1234"
    }
  }

  override_data {
    target = data.aws_nat_gateway.existing
    values = {
      id                       = "nat-0abc1234"
      vpc_id                   = "vpc-0999"
      state                    = "available"
      connectivity_type        = "public"
      public_ip                = "203.0.113.10"
      secondary_allocation_ids = []
      availability_mode        = "zonal"
    }
  }

  expect_failures = [data.aws_nat_gateway.existing]
}

run "rejects_a_nat_that_is_not_available" {
  command = plan

  variables {
    existing_vpc = {
      vpc_id             = "vpc-0123"
      public_subnet_ids  = ["subnet-a", "subnet-b"]
      private_subnet_ids = ["subnet-c", "subnet-d"]
      nat_gateway_id     = "nat-0abc1234"
    }
  }

  override_data {
    target = data.aws_nat_gateway.existing
    values = {
      id                       = "nat-0abc1234"
      vpc_id                   = "vpc-0123"
      state                    = "deleted"
      connectivity_type        = "public"
      public_ip                = "203.0.113.10"
      secondary_allocation_ids = []
      availability_mode        = "zonal"
    }
  }

  expect_failures = [data.aws_nat_gateway.existing]
}

run "rejects_a_private_nat" {
  command = plan

  variables {
    existing_vpc = {
      vpc_id             = "vpc-0123"
      public_subnet_ids  = ["subnet-a", "subnet-b"]
      private_subnet_ids = ["subnet-c", "subnet-d"]
      nat_gateway_id     = "nat-0abc1234"
    }
  }

  override_data {
    target = data.aws_nat_gateway.existing
    values = {
      id                       = "nat-0abc1234"
      vpc_id                   = "vpc-0123"
      state                    = "available"
      connectivity_type        = "private"
      public_ip                = ""
      secondary_allocation_ids = []
      availability_mode        = "zonal"
    }
  }

  expect_failures = [data.aws_nat_gateway.existing]
}

run "rejects_a_nat_with_secondary_ips" {
  command = plan

  variables {
    existing_vpc = {
      vpc_id             = "vpc-0123"
      public_subnet_ids  = ["subnet-a", "subnet-b"]
      private_subnet_ids = ["subnet-c", "subnet-d"]
      nat_gateway_id     = "nat-0abc1234"
    }
  }

  override_data {
    target = data.aws_nat_gateway.existing
    values = {
      id                       = "nat-0abc1234"
      vpc_id                   = "vpc-0123"
      state                    = "available"
      connectivity_type        = "public"
      public_ip                = "203.0.113.10"
      secondary_allocation_ids = ["eipalloc-0two"]
      availability_mode        = "zonal"
    }
  }

  expect_failures = [data.aws_nat_gateway.existing]
}

run "rejects_a_regional_nat" {
  command = plan

  variables {
    existing_vpc = {
      vpc_id             = "vpc-0123"
      public_subnet_ids  = ["subnet-a", "subnet-b"]
      private_subnet_ids = ["subnet-c", "subnet-d"]
      nat_gateway_id     = "nat-0abc1234"
    }
  }

  override_data {
    target = data.aws_nat_gateway.existing
    values = {
      id                       = "nat-0abc1234"
      vpc_id                   = "vpc-0123"
      state                    = "available"
      connectivity_type        = "public"
      public_ip                = "203.0.113.10"
      secondary_allocation_ids = []
      availability_mode        = "regional"
      auto_scaling_ips         = "enabled"
      regional_nat_gateway_address = [
        { allocation_id = "eipalloc-0a", public_ip = "203.0.113.10", availability_zone = "eu-west-1a" },
        { allocation_id = "eipalloc-0b", public_ip = "198.51.100.20", availability_zone = "eu-west-1b" },
      ]
    }
  }

  expect_failures = [data.aws_nat_gateway.existing]
}

run "rejects_app_subnets_routing_to_another_nat" {
  command = plan

  variables {
    existing_vpc = {
      vpc_id             = "vpc-0123"
      public_subnet_ids  = ["subnet-a", "subnet-b"]
      private_subnet_ids = ["subnet-c", "subnet-d"]
      nat_gateway_id     = "nat-0abc1234"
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
          nat_gateway_id             = "nat-0other999"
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

  expect_failures = [data.aws_route_table.existing_app]
}

run "rejects_public_app_subnets" {
  command = plan

  variables {
    existing_vpc = {
      vpc_id             = "vpc-0123"
      public_subnet_ids  = ["subnet-a", "subnet-b"]
      private_subnet_ids = ["subnet-c", "subnet-d"]
      nat_gateway_id     = "nat-0abc1234"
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
          gateway_id                 = "igw-0abc"
          instance_id                = ""
          local_gateway_id           = ""
          nat_gateway_id             = ""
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

  expect_failures = [data.aws_route_table.existing_app]
}

run "rejects_app_subnets_without_a_default_route" {
  command = plan

  variables {
    existing_vpc = {
      vpc_id             = "vpc-0123"
      public_subnet_ids  = ["subnet-a", "subnet-b"]
      private_subnet_ids = ["subnet-c", "subnet-d"]
      nat_gateway_id     = "nat-0abc1234"
    }
  }

  override_data {
    target = data.aws_route_table.existing_app
    values = {
      vpc_id = "vpc-0123"
      routes = [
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

  expect_failures = [data.aws_route_table.existing_app]
}

run "rejects_ipv6_egress_around_the_nat" {
  command = plan

  variables {
    existing_vpc = {
      vpc_id             = "vpc-0123"
      public_subnet_ids  = ["subnet-a", "subnet-b"]
      private_subnet_ids = ["subnet-c", "subnet-d"]
      nat_gateway_id     = "nat-0abc1234"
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
        {
          cidr_block                 = ""
          ipv6_cidr_block            = "::/0"
          destination_prefix_list_id = ""
          carrier_gateway_id         = ""
          core_network_arn           = ""
          egress_only_gateway_id     = "eigw-0abc"
          gateway_id                 = ""
          instance_id                = ""
          local_gateway_id           = ""
          nat_gateway_id             = ""
          network_interface_id       = ""
          odb_network_arn            = ""
          transit_gateway_id         = ""
          vpc_endpoint_id            = ""
          vpc_peering_connection_id  = ""
        },
      ]
    }
  }

  expect_failures = [data.aws_route_table.existing_app]
}

run "rejects_a_route_table_in_another_vpc" {
  command = plan

  variables {
    existing_vpc = {
      vpc_id             = "vpc-0123"
      public_subnet_ids  = ["subnet-a", "subnet-b"]
      private_subnet_ids = ["subnet-c", "subnet-d"]
      nat_gateway_id     = "nat-0abc1234"
    }
  }

  override_data {
    target = data.aws_route_table.existing_app
    values = {
      vpc_id = "vpc-0999"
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

  expect_failures = [data.aws_route_table.existing_app]
}

run "rejects_one_stray_subnet" {
  command = plan

  variables {
    existing_vpc = {
      vpc_id             = "vpc-0123"
      public_subnet_ids  = ["subnet-a", "subnet-b"]
      private_subnet_ids = ["subnet-c", "subnet-d"]
      nat_gateway_id     = "nat-0abc1234"
    }
  }

  override_data {
    target = data.aws_route_table.existing_app["subnet-c"]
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

  override_data {
    target = data.aws_route_table.existing_app["subnet-d"]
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
          nat_gateway_id             = "nat-0other999"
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

  expect_failures = [data.aws_route_table.existing_app]
}

run "rejects_a_tiny_vpc_cidr" {
  command = plan

  variables {
    vpc_cidr = "10.0.0.0/24"
  }

  expect_failures = [var.vpc_cidr]
}

run "data_tier_only_from_app" {
  command = plan

  assert {
    condition = alltrue([
      for r in aws_vpc_security_group_ingress_rule.data : r.cidr_ipv4 == null && r.cidr_ipv6 == null && r.to_port == r.from_port
    ])
    error_message = "The data tier must be reachable on single ports and from no CIDR."
  }

  assert {
    condition     = jsonencode(sort([for r in aws_vpc_security_group_ingress_rule.data : tostring(r.from_port)])) == jsonencode(["5432", "6379"])
    error_message = "The data tier opens exactly 5432 and 6379."
  }
}

run "app_tier_only_from_alb" {
  command = plan

  assert {
    condition     = aws_vpc_security_group_ingress_rule.app_from_alb.from_port == 8080 && aws_vpc_security_group_ingress_rule.app_from_alb.cidr_ipv4 == null
    error_message = "The app tier takes the container port from the load balancer only."
  }
}

run "app_tier_follows_the_container_port" {
  command = plan

  variables {
    container_port = 9000
  }

  assert {
    condition     = aws_vpc_security_group_ingress_rule.app_from_alb.from_port == 9000 && aws_vpc_security_group_ingress_rule.app_from_alb.to_port == 9000
    error_message = "The app tier must follow container_port."
  }
}
