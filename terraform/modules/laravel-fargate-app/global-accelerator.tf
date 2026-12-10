# Optional Global Accelerator: two static anycast IPs in front of the load
# balancer, whose own IPs change, for partners who allow-list inbound IPs.
# Client IPs are preserved; TLS still ends at the load balancer. Its API
# exists only in us-west-2, hence the aws.us_west_2 provider.

resource "aws_globalaccelerator_accelerator" "this" {
  provider = aws.us_west_2
  count    = var.global_accelerator_enabled ? 1 : 0

  name            = var.name
  ip_address_type = "IPV4"
  enabled         = true

  tags = local.tags

  # Replacing it would hand out new IPs: never by a plan.
  lifecycle {
    prevent_destroy = true
  }
}

resource "aws_globalaccelerator_listener" "this" {
  provider = aws.us_west_2
  count    = var.global_accelerator_enabled ? 1 : 0

  accelerator_arn = aws_globalaccelerator_accelerator.this[0].id
  protocol        = "TCP"
  client_affinity = "NONE"

  port_range {
    from_port = 80
    to_port   = 80
  }

  port_range {
    from_port = 443
    to_port   = 443
  }
}

resource "aws_globalaccelerator_endpoint_group" "this" {
  provider = aws.us_west_2
  count    = var.global_accelerator_enabled ? 1 : 0

  listener_arn            = aws_globalaccelerator_listener.this[0].id
  endpoint_group_region   = local.region
  health_check_protocol   = "HTTPS"
  health_check_path       = var.health_check_path
  health_check_port       = 443
  traffic_dial_percentage = 100

  endpoint_configuration {
    endpoint_id                    = aws_lb.this.arn
    client_ip_preservation_enabled = true
    weight                         = 100
  }
}
