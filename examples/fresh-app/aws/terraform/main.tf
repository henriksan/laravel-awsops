data "aws_caller_identity" "current" {}

module "app" {
  # Shipped with the Composer package, so run composer install before
  # terraform init; upgrading the package upgrades the module.
  source = "../../vendor/henriksan/laravel-awsops/terraform/modules/laravel-fargate-app"

  providers = {
    aws           = aws
    aws.us_west_2 = aws.us_west_2
  }

  name              = var.name
  domain_name       = var.domain_name
  route53_zone_id   = var.route53_zone_id
  github_repository = var.github_repository
  infra_mode        = var.infra_mode
  infra_modes_file  = "${path.module}/infra-modes.json"
  db_dump_enabled   = var.db_dump_enabled

  s3_buckets = {
    files = {}
  }

  # Plain environment of both roles. Task definitions are readable, so
  # nothing secret goes here: secrets live in the app secret. AWS_BUCKET is
  # the module's name for the files bucket.
  environment = merge({
    APP_ENV            = "production"
    APP_URL            = "https://${var.domain_name}"
    LOG_CHANNEL        = "stderr"
    AWS_DEFAULT_REGION = var.region
    AWS_BUCKET         = "${var.name}-files-${data.aws_caller_identity.current.account_id}"
  }, var.environment)
}
