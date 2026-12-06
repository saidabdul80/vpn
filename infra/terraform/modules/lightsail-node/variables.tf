variable "name" {
  description = "Node name, e.g. gb-lon-01. Also the DNS label under the VPN domain."
  type        = string
  validation {
    condition     = can(regex("^[a-z]{2}-[a-z]{3}-[0-9]{2}$", var.name))
    error_message = "Name must look like <country>-<city>-<nn>, e.g. gb-lon-01."
  }
}

variable "availability_zone" {
  description = "Lightsail availability zone, e.g. eu-west-2a."
  type        = string
}

variable "bundle_id" {
  description = "Lightsail bundle (size). Verify current IDs with `aws lightsail get-bundles`."
  type        = string
  default     = "small_3_0"
}

variable "blueprint_id" {
  description = "OS image."
  type        = string
  default     = "ubuntu_24_04"
}

variable "key_pair_name" {
  description = "Existing Lightsail key pair used for the initial SSH login (Ansible)."
  type        = string
}

variable "ssh_allowed_cidrs" {
  description = "CIDRs allowed to reach SSH. Never 0.0.0.0/0."
  type        = list(string)
  validation {
    condition     = length(var.ssh_allowed_cidrs) > 0 && !contains(var.ssh_allowed_cidrs, "0.0.0.0/0")
    error_message = "Provide at least one admin CIDR and do not open SSH to the world."
  }
}

variable "wg_port" {
  type    = number
  default = 51820
}

variable "wg_alt_ports" {
  description = "Extra UDP ports redirected to WireGuard on the node (for restrictive networks)."
  type        = list(number)
  default     = [443]
}

variable "proxy_port" {
  description = "TCP port of the browser proxy gateway."
  type        = number
  default     = 8443
}

variable "proxy_alt_ports" {
  description = "Extra TCP ports redirected to the proxy gateway on the node (browsers use 443)."
  type        = list(number)
  default     = [443]
}

variable "acme_http_open" {
  description = "Open TCP 80 for Let's Encrypt HTTP-01 issuance and renewal."
  type        = bool
  default     = true
}

variable "tags" {
  type    = map(string)
  default = {}
}
