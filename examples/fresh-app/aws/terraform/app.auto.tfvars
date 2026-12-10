# This app's AWS settings (none secret). Edit domain_name, route53_zone_id
# and github_repository before the first apply.
name              = "fresh-app"
region            = "eu-west-1"
domain_name       = "fresh-app.example.com"
route53_zone_id   = "Z0123456789EXAMPLE"
github_repository = "owner/repo"
# Developer database dumps (aws-db-dump.yml).
db_dump_enabled = false
