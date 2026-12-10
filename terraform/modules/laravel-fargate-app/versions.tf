terraform {
  required_version = ">= 1.10.0"

  required_providers {
    aws = {
      source  = "hashicorp/aws"
      version = ">= 6.0, < 7.0"
      # Global Accelerator's API exists only in us-west-2. A module cannot
      # declare providers, so callers always pass aws.us_west_2 (a provider
      # configured with region = "us-west-2"), even when the accelerator is off.
      configuration_aliases = [aws.us_west_2]
    }
  }
}
