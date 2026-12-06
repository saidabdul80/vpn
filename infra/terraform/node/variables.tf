variable "name" { type = string }
variable "region" {
  description = "Lightsail region, e.g. eu-west-2."
  type        = string
}
variable "availability_zone" { type = string }
variable "bundle_id" {
  type    = string
  default = "small_3_0"
}
variable "key_pair_name" { type = string }
variable "ssh_allowed_cidrs" { type = list(string) }

variable "dns_zone_name" {
  description = "Route 53 hosted zone that holds the VPN domain."
  type        = string
  default     = "ashlabtech.ng"
}
variable "vpn_domain" {
  description = "Base domain for nodes; a node gets <name>.<vpn_domain>."
  type        = string
  default     = "vpn.ashlabtech.ng"
}
variable "manage_dns" {
  type    = bool
  default = true
}
