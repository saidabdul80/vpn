module "node" {
  source            = "../modules/lightsail-node"
  name              = var.name
  availability_zone = var.availability_zone
  bundle_id         = var.bundle_id
  key_pair_name     = var.key_pair_name
  ssh_allowed_cidrs = var.ssh_allowed_cidrs
}

data "aws_route53_zone" "vpn" {
  count    = var.manage_dns ? 1 : 0
  provider = aws.dns
  name     = var.dns_zone_name
}

resource "aws_route53_record" "node" {
  count    = var.manage_dns ? 1 : 0
  provider = aws.dns
  zone_id  = data.aws_route53_zone.vpn[0].zone_id
  name     = "${var.name}.${var.vpn_domain}"
  type     = "A"
  ttl      = 300
  records  = [module.node.public_ipv4]
}
