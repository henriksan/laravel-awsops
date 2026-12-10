module "app" {
  source = "../../modules/laravel-fargate-app"

  providers = {
    aws           = aws
    aws.us_west_2 = aws.us_west_2
  }

  name              = var.name
  domain_name       = var.domain_name
  route53_zone_id   = var.route53_zone_id
  github_repository = var.github_repository
  infra_mode        = var.infra_mode

  s3_buckets = {
    files = {}
  }
}
