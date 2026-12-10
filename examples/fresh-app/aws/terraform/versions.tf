terraform {
  required_version = ">= 1.10.0"

  required_providers {
    aws = {
      source  = "hashicorp/aws"
      version = "~> 6.71"
    }
  }

  # Partial configuration: the bucket, key and region come from backend.hcl
  # locally (terraform init -backend-config=backend.hcl) and from
  # -backend-config flags in .github/workflows/aws-infra.yml.
  backend "s3" {}
}
