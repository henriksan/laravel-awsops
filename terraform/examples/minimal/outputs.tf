output "web_url" {
  description = "Public URL of the web service."
  value       = module.app.web_url
}

output "nat_public_ip" {
  description = "The NAT gateway's Elastic IP: the app's static egress IP."
  value       = module.app.nat_public_ip
}

output "nat_gateway_ids" {
  description = "The app's one NAT gateway."
  value       = module.app.nat_gateway_ids
}

output "ops_aws_app" {
  description = "The app's ops.aws.apps entry for the ops console."
  value       = module.app.ops_aws_app
}

output "ops_registry" {
  description = "The app's row for the ops console's app registry."
  value       = module.app.ops_registry
}

output "github_deploy_role_arn" {
  description = "Role GitHub Actions assumes to deploy from main; null without github_repository."
  value       = module.app.github_deploy_role_arn
}

output "ecr_repository_url" {
  description = "ECR repository the deploy pushes the image to."
  value       = module.app.ecr_repository_url
}

output "security_posture" {
  description = "Security properties read from the planned resources (no secret values)."
  value       = module.app.security_posture
}
