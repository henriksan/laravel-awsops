terraform {
  required_version = ">= 1.10.0"

  required_providers {
    aws = {
      source  = "hashicorp/aws"
      version = "~> 6.71"
    }
  }

  # No backend: state stays local in this example. A real root keeps its
  # state in an S3 backend (see the module README).
}
