# Network: one VPC over three AZs with public, app and data tiers and exactly
# one NAT gateway for the app's egress. With existing_vpc the module creates
# no network resources (only security groups) and verifies the VPC's egress.

locals {
  create_vpc = var.existing_vpc == null
  az_count   = 3
}

data "aws_availability_zones" "available" {
  count = local.create_vpc ? 1 : 0

  state = "available"
}

# --- Create path -------------------------------------------------------------

resource "aws_vpc" "this" {
  count = local.create_vpc ? 1 : 0

  cidr_block           = var.vpc_cidr
  enable_dns_support   = true
  enable_dns_hostnames = true

  tags = merge(local.tags, { Name = var.name })
}

resource "aws_internet_gateway" "this" {
  count = local.create_vpc ? 1 : 0

  vpc_id = aws_vpc.this[0].id

  tags = merge(local.tags, { Name = "${var.name}-igw" })
}

resource "aws_subnet" "public" {
  count = local.create_vpc ? local.az_count : 0

  vpc_id                  = aws_vpc.this[0].id
  cidr_block              = cidrsubnet(var.vpc_cidr, 8, count.index)
  availability_zone       = data.aws_availability_zones.available[0].names[count.index]
  map_public_ip_on_launch = false

  tags = merge(local.tags, { Name = "${var.name}-public-${count.index}", Tier = "public" })
}

resource "aws_subnet" "app" {
  count = local.create_vpc ? local.az_count : 0

  vpc_id                  = aws_vpc.this[0].id
  cidr_block              = cidrsubnet(var.vpc_cidr, 8, 10 + count.index)
  availability_zone       = data.aws_availability_zones.available[0].names[count.index]
  map_public_ip_on_launch = false

  tags = merge(local.tags, { Name = "${var.name}-app-${count.index}", Tier = "app" })
}

resource "aws_subnet" "data" {
  count = local.create_vpc ? local.az_count : 0

  vpc_id                  = aws_vpc.this[0].id
  cidr_block              = cidrsubnet(var.vpc_cidr, 8, 20 + count.index)
  availability_zone       = data.aws_availability_zones.available[0].names[count.index]
  map_public_ip_on_launch = false

  tags = merge(local.tags, { Name = "${var.name}-data-${count.index}", Tier = "data" })
}

resource "aws_route_table" "public" {
  count = local.create_vpc ? 1 : 0

  vpc_id = aws_vpc.this[0].id

  tags = merge(local.tags, { Name = "${var.name}-public" })
}

resource "aws_route" "public_internet" {
  count = local.create_vpc ? 1 : 0

  route_table_id         = aws_route_table.public[0].id
  destination_cidr_block = "0.0.0.0/0"
  gateway_id             = aws_internet_gateway.this[0].id
}

resource "aws_route_table_association" "public" {
  count = local.create_vpc ? local.az_count : 0

  subnet_id      = aws_subnet.public[count.index].id
  route_table_id = aws_route_table.public[0].id
}

# The static egress IP partners allow-list; exactly one NAT gateway, never more.
resource "aws_eip" "nat" {
  count = local.create_vpc ? 1 : 0

  domain = "vpc"

  tags = merge(local.tags, { Name = "${var.name}-nat" })

  lifecycle {
    prevent_destroy = true
  }
}

resource "aws_nat_gateway" "main" {
  count = local.create_vpc ? 1 : 0

  allocation_id = aws_eip.nat[0].id
  subnet_id     = aws_subnet.public[0].id

  tags = merge(local.tags, { Name = "${var.name}-nat" })

  depends_on = [aws_internet_gateway.this]
}

resource "aws_route_table" "app" {
  count = local.create_vpc ? 1 : 0

  vpc_id = aws_vpc.this[0].id

  tags = merge(local.tags, { Name = "${var.name}-app" })
}

resource "aws_route" "app_nat" {
  count = local.create_vpc ? 1 : 0

  route_table_id         = aws_route_table.app[0].id
  destination_cidr_block = "0.0.0.0/0"
  nat_gateway_id         = aws_nat_gateway.main[0].id
}

resource "aws_route_table_association" "app" {
  count = local.create_vpc ? local.az_count : 0

  subnet_id      = aws_subnet.app[count.index].id
  route_table_id = aws_route_table.app[0].id
}

# The data tier has no route beyond the VPC (and the S3 gateway endpoint).
resource "aws_route_table" "data" {
  count = local.create_vpc ? 1 : 0

  vpc_id = aws_vpc.this[0].id

  tags = merge(local.tags, { Name = "${var.name}-data" })
}

resource "aws_route_table_association" "data" {
  count = local.create_vpc ? local.az_count : 0

  subnet_id      = aws_subnet.data[count.index].id
  route_table_id = aws_route_table.data[0].id
}

resource "aws_vpc_endpoint" "s3" {
  count = local.create_vpc ? 1 : 0

  vpc_id            = aws_vpc.this[0].id
  service_name      = "com.amazonaws.${local.region}.s3"
  vpc_endpoint_type = "Gateway"
  route_table_ids   = [aws_route_table.app[0].id, aws_route_table.data[0].id]

  tags = merge(local.tags, { Name = "${var.name}-s3" })
}

# --- Existing path: verify, change nothing ------------------------------------

data "aws_nat_gateway" "existing" {
  count = local.create_vpc ? 0 : 1

  id = var.existing_vpc.nat_gateway_id

  lifecycle {
    postcondition {
      condition     = self.vpc_id == var.existing_vpc.vpc_id
      error_message = "NAT gateway ${self.id} is in ${self.vpc_id}, not ${var.existing_vpc.vpc_id}."
    }

    postcondition {
      condition     = self.state == "available"
      error_message = "NAT gateway ${self.id} is ${self.state}."
    }

    postcondition {
      condition     = self.connectivity_type == "public" && self.public_ip != null && self.public_ip != ""
      error_message = "NAT gateway ${self.id} must be a public NAT with an Elastic IP (the static egress IP)."
    }

    postcondition {
      condition     = length(coalesce(self.secondary_allocation_ids, [])) == 0
      error_message = "NAT gateway ${self.id} has secondary Elastic IPs: traffic would leave from more than one address."
    }

    # A regional NAT gets an Elastic IP per availability zone (and can add more
    # automatically), so its traffic would leave from several addresses. A null
    # or empty mode is zonal (coalesce skips both, so it never errors).
    postcondition {
      condition     = coalesce(self.availability_mode, "zonal") == "zonal" && try(length(self.regional_nat_gateway_address), 0) == 0
      error_message = "NAT gateway ${self.id} must be a zonal NAT: a regional NAT sends traffic from more than one address."
    }
  }
}

# One lookup per app subnet: the same list the ECS services run in.
data "aws_route_table" "existing_app" {
  for_each = toset(try(var.existing_vpc.private_subnet_ids, []))

  subnet_id = each.key

  lifecycle {
    postcondition {
      condition     = self.vpc_id == var.existing_vpc.vpc_id
      error_message = "The route table of ${each.key} is in ${self.vpc_id}, not ${var.existing_vpc.vpc_id}."
    }

    # A route table holds one route per destination, so this refuses an IGW,
    # another NAT, a transit gateway or a missing default route.
    postcondition {
      condition     = length([for r in self.routes : r if r.cidr_block == "0.0.0.0/0" && r.nat_gateway_id == var.existing_vpc.nat_gateway_id]) == 1
      error_message = "App subnet ${each.key} must send 0.0.0.0/0 through ${var.existing_vpc.nat_gateway_id}, the one NAT gateway."
    }

    postcondition {
      condition     = length([for r in self.routes : r if r.ipv6_cidr_block == "::/0"]) == 0
      error_message = "App subnet ${each.key} has an IPv6 default route that bypasses the static egress IP."
    }
  }
}

locals {
  vpc_id            = local.create_vpc ? one(aws_vpc.this[*].id) : var.existing_vpc.vpc_id
  public_subnet_ids = local.create_vpc ? aws_subnet.public[*].id : var.existing_vpc.public_subnet_ids
  app_subnet_ids    = local.create_vpc ? aws_subnet.app[*].id : var.existing_vpc.private_subnet_ids
  data_subnet_ids   = local.create_vpc ? aws_subnet.data[*].id : coalesce(var.existing_vpc.data_subnet_ids, var.existing_vpc.private_subnet_ids)
  nat_gateway_ids   = local.create_vpc ? aws_nat_gateway.main[*].id : data.aws_nat_gateway.existing[*].id
  egress_ip         = local.create_vpc ? one(aws_eip.nat[*].public_ip) : one(data.aws_nat_gateway.existing[*].public_ip)
}

# --- Security tiers ----------------------------------------------------------

resource "aws_security_group" "alb" {
  name        = "${var.name}-alb"
  description = "Public load balancer for ${var.name}"
  vpc_id      = local.vpc_id

  tags = merge(local.tags, { Name = "${var.name}-alb" })
}

resource "aws_vpc_security_group_ingress_rule" "alb_https" {
  security_group_id = aws_security_group.alb.id
  description       = "HTTPS from the internet"
  ip_protocol       = "tcp"
  from_port         = 443
  to_port           = 443
  cidr_ipv4         = "0.0.0.0/0"

  tags = merge(local.tags, { Name = "${var.name}-alb-https" })
}

resource "aws_vpc_security_group_ingress_rule" "alb_http" {
  security_group_id = aws_security_group.alb.id
  description       = "HTTP from the internet (redirected to HTTPS)"
  ip_protocol       = "tcp"
  from_port         = 80
  to_port           = 80
  cidr_ipv4         = "0.0.0.0/0"

  tags = merge(local.tags, { Name = "${var.name}-alb-http" })
}

resource "aws_vpc_security_group_egress_rule" "alb_to_app" {
  security_group_id            = aws_security_group.alb.id
  description                  = "To the app containers"
  ip_protocol                  = "tcp"
  from_port                    = var.container_port
  to_port                      = var.container_port
  referenced_security_group_id = aws_security_group.app.id

  tags = merge(local.tags, { Name = "${var.name}-alb-to-app" })
}

resource "aws_security_group" "app" {
  name        = "${var.name}-app"
  description = "App tasks of ${var.name}"
  vpc_id      = local.vpc_id

  tags = merge(local.tags, { Name = "${var.name}-app" })
}

resource "aws_vpc_security_group_ingress_rule" "app_from_alb" {
  security_group_id            = aws_security_group.app.id
  description                  = "From the load balancer only"
  ip_protocol                  = "tcp"
  from_port                    = var.container_port
  to_port                      = var.container_port
  referenced_security_group_id = aws_security_group.alb.id

  tags = merge(local.tags, { Name = "${var.name}-app-from-alb" })
}

resource "aws_vpc_security_group_egress_rule" "app_all" {
  security_group_id = aws_security_group.app.id
  description       = "Outbound through the NAT gateway"
  ip_protocol       = "-1"
  cidr_ipv4         = "0.0.0.0/0"

  tags = merge(local.tags, { Name = "${var.name}-app-out" })
}

# The data tier: reachable only from the app tier, no egress rule.
resource "aws_security_group" "data" {
  name        = "${var.name}-data"
  description = "Database and cache of ${var.name}"
  vpc_id      = local.vpc_id

  tags = merge(local.tags, { Name = "${var.name}-data" })
}

resource "aws_vpc_security_group_ingress_rule" "data" {
  for_each = { postgres = 5432, valkey = 6379 }

  security_group_id            = aws_security_group.data.id
  description                  = "${each.key} from the app tier only"
  ip_protocol                  = "tcp"
  from_port                    = each.value
  to_port                      = each.value
  referenced_security_group_id = aws_security_group.app.id

  tags = merge(local.tags, { Name = "${var.name}-data-${each.key}" })
}
