# The single app secret: created empty (<name>/app) or referenced by secret_arn.
# Its values never pass through Terraform; fill it before tasks start.

resource "aws_secretsmanager_secret" "app" {
  count = var.secret_arn == null ? 1 : 0

  name                    = local.secret_name
  description             = "Secret env keys of ${var.name}"
  recovery_window_in_days = 30

  tags = local.tags
}

locals {
  app_secret_arn = var.secret_arn == null ? aws_secretsmanager_secret.app[0].arn : var.secret_arn
  # Built from the name for policies (D5); the created secret's ARN ends in a random 6-character suffix.
  app_secret_policy_arn = var.secret_arn == null ? "arn:${local.partition}:secretsmanager:${local.region}:${local.account_id}:secret:${local.secret_name}-??????" : var.secret_arn
  # The SecretId the console uses: the created secret's name (known at plan) or the referenced ARN.
  app_secret_id = var.secret_arn == null ? local.secret_name : var.secret_arn
}
