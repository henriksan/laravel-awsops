variable "region" {
  type        = string
  default     = "eu-west-1"
  description = "AWS region of the app."
}

variable "name" {
  type        = string
  default     = "example"
  description = "App name: prefixes every resource, the ECS cluster and the alarms."
}

variable "domain_name" {
  type        = string
  description = "Public host name of the web service, e.g. app.example.com."
}

variable "route53_zone_id" {
  type        = string
  description = "Route 53 hosted zone that holds domain_name."
}

variable "github_repository" {
  type        = string
  default     = null
  description = "owner/repo allowed to deploy from main through GitHub OIDC; null creates no deploy role."
}

variable "infra_mode" {
  type        = string
  default     = "minimal"
  description = "Infra mode (minimal, normal, baseline, production, max); set in mode.auto.tfvars."
}
