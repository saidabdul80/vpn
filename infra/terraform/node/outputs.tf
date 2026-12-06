output "name" { value = module.node.name }
output "public_ipv4" { value = module.node.public_ipv4 }
output "fqdn" { value = "${var.name}.${var.vpn_domain}" }
