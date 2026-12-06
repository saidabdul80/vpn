terraform {
  required_version = ">= 1.6"
  required_providers {
    aws = {
      source  = "hashicorp/aws"
      version = ">= 5.0"
    }
  }
  # Partial config: bucket/key/region/dynamodb_table are passed with -backend-config
  # (see infra/scripts/provision-node.sh). One state file per node.
  backend "s3" {}
}

provider "aws" {
  region = var.region
  default_tags {
    tags = { "ashlab:managed-by" = "terraform" }
  }
}

# Route 53 lives in us-east-1 conceptually (global); any region works for the API.
provider "aws" {
  alias  = "dns"
  region = "us-east-1"
}
