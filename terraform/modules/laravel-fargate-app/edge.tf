# Edge: a public, TLS-only Application Load Balancer. HTTPS (TLS 1.3 policy)
# forwards to web, or to ops for ops_domain_name; HTTP only redirects to
# HTTPS. The certificate is created and DNS-validated in route53_zone_id, or
# given as certificate_arn. Route 53 aliases point to the Global Accelerator
# when it is on, otherwise to the load balancer.

locals {
  domain_names       = toset(compact([var.domain_name, var.ops_domain_name]))
  create_certificate = var.certificate_arn == null
}

resource "aws_acm_certificate" "this" {
  count = local.create_certificate ? 1 : 0

  domain_name               = var.domain_name
  subject_alternative_names = compact([var.ops_domain_name])
  validation_method         = "DNS"

  tags = local.tags

  lifecycle {
    create_before_destroy = true
  }
}

locals {
  # Validation options by domain name (unknown at plan; the for_each keys come
  # from the known domain list instead).
  certificate_validation = local.create_certificate ? {
    for o in aws_acm_certificate.this[0].domain_validation_options : o.domain_name => o
  } : {}
}

resource "aws_route53_record" "certificate_validation" {
  for_each = local.create_certificate ? local.domain_names : toset([])

  zone_id         = var.route53_zone_id
  name            = local.certificate_validation[each.key].resource_record_name
  type            = local.certificate_validation[each.key].resource_record_type
  records         = [local.certificate_validation[each.key].resource_record_value]
  ttl             = 300
  allow_overwrite = true
}

resource "aws_acm_certificate_validation" "this" {
  count = local.create_certificate ? 1 : 0

  certificate_arn         = aws_acm_certificate.this[0].arn
  validation_record_fqdns = [for r in aws_route53_record.certificate_validation : r.fqdn]
}

locals {
  certificate_arn = local.create_certificate ? aws_acm_certificate_validation.this[0].certificate_arn : var.certificate_arn
}

resource "aws_lb" "this" {
  name                       = var.name
  internal                   = false
  load_balancer_type         = "application"
  security_groups            = [aws_security_group.alb.id]
  subnets                    = local.public_subnet_ids
  drop_invalid_header_fields = true
  idle_timeout               = 120

  tags = local.tags
}

resource "aws_lb_target_group" "web" {
  name                 = "${var.name}-web"
  port                 = var.container_port
  protocol             = "HTTP"
  target_type          = "ip"
  vpc_id               = local.vpc_id
  deregistration_delay = 30

  health_check {
    path                = var.health_check_path
    matcher             = "200"
    interval            = 15
    timeout             = 10
    healthy_threshold   = 2
    unhealthy_threshold = 5
  }

  tags = local.tags
}

resource "aws_lb_target_group" "ops" {
  count = var.ops_domain_name != null ? 1 : 0

  name                 = "${var.name}-ops"
  port                 = var.container_port
  protocol             = "HTTP"
  target_type          = "ip"
  vpc_id               = local.vpc_id
  deregistration_delay = 30

  health_check {
    path                = var.health_check_path
    matcher             = "200"
    interval            = 15
    timeout             = 10
    healthy_threshold   = 2
    unhealthy_threshold = 5
  }

  tags = local.tags
}

resource "aws_lb_listener" "https" {
  load_balancer_arn = aws_lb.this.arn
  port              = 443
  protocol          = "HTTPS"
  ssl_policy        = "ELBSecurityPolicy-TLS13-1-2-2021-06"
  certificate_arn   = local.certificate_arn

  default_action {
    type             = "forward"
    target_group_arn = aws_lb_target_group.web.arn
  }

  tags = local.tags
}

resource "aws_lb_listener" "http" {
  load_balancer_arn = aws_lb.this.arn
  port              = 80
  protocol          = "HTTP"

  default_action {
    type = "redirect"

    redirect {
      port        = "443"
      protocol    = "HTTPS"
      status_code = "HTTP_301"
    }
  }

  tags = local.tags
}

resource "aws_lb_listener_rule" "ops" {
  count = var.ops_domain_name != null ? 1 : 0

  listener_arn = aws_lb_listener.https.arn
  priority     = 10

  action {
    type             = "forward"
    target_group_arn = aws_lb_target_group.ops[0].arn
  }

  condition {
    host_header {
      values = [var.ops_domain_name]
    }
  }

  tags = local.tags
}

resource "aws_route53_record" "alias" {
  for_each = var.route53_zone_id != null ? local.domain_names : toset([])

  zone_id = var.route53_zone_id
  name    = each.key
  type    = "A"

  alias {
    name                   = var.global_accelerator_enabled ? aws_globalaccelerator_accelerator.this[0].dns_name : aws_lb.this.dns_name
    zone_id                = var.global_accelerator_enabled ? aws_globalaccelerator_accelerator.this[0].hosted_zone_id : aws_lb.this.zone_id
    evaluate_target_health = true
  }
}
