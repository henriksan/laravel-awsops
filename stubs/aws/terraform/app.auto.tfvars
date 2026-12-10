# This app's AWS settings (none secret). Edit domain_name, route53_zone_id
# and github_repository before the first apply.
name              = "__AWSOPS_APP_NAME__"
region            = "__AWSOPS_REGION__"
domain_name       = "__AWSOPS_APP_NAME__.example.com"
route53_zone_id   = "Z0123456789EXAMPLE"
github_repository = "owner/repo"
# Developer database dumps (aws-db-dump.yml).
db_dump_enabled = false
