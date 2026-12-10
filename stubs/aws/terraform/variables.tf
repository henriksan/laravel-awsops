variable "region" {
  type        = string
  description = "AWS region of the app."
}

variable "name" {
  type        = string
  description = "App name: prefixes every resource, the ECS cluster and the alarms; the ops console app id."
}

variable "domain_name" {
  type        = string
  description = "Public host name of the web service, e.g. shop.example.com."
}

variable "route53_zone_id" {
  type        = string
  default     = null
  description = "Route 53 hosted zone that holds domain_name; null manages DNS elsewhere (then give the module a certificate_arn)."
}

variable "github_repository" {
  type        = string
  description = "owner/repo allowed to deploy from main through GitHub OIDC."
}

variable "infra_mode" {
  type        = string
  default     = "minimal"
  description = "Infra mode (minimal, normal, baseline, production, max); set in mode.auto.tfvars; the ops console switches it."
}

variable "db_dump_enabled" {
  type        = bool
  default     = false
  description = "Adds the developer database dump task and its private, short-lived bucket (aws-db-dump.yml)."
}

variable "environment" {
  type        = map(string)
  default     = {}
  description = "Extra plain environment variables of both roles; nothing secret (task definitions are readable)."
}
