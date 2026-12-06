locals {
  tags = merge({ "ashlab:role" = "vpn-node", "ashlab:node" = var.name }, var.tags)
}

resource "aws_lightsail_instance" "node" {
  name              = var.name
  availability_zone = var.availability_zone
  blueprint_id      = var.blueprint_id
  bundle_id         = var.bundle_id
  key_pair_name     = var.key_pair_name
  ip_address_type   = "ipv4" # v1 tunnels are IPv4-only; no IPv6 on the node avoids leak paths.
  tags              = local.tags
}

resource "aws_lightsail_static_ip" "node" {
  name = "${var.name}-ip"
}

resource "aws_lightsail_static_ip_attachment" "node" {
  static_ip_name = aws_lightsail_static_ip.node.name
  instance_name  = aws_lightsail_instance.node.name
}

# Lightsail's own firewall. The node also runs a default-deny nftables ruleset.
resource "aws_lightsail_instance_public_ports" "node" {
  instance_name = aws_lightsail_instance.node.name

  port_info {
    protocol  = "tcp"
    from_port = 22
    to_port   = 22
    cidrs     = var.ssh_allowed_cidrs
  }

  port_info {
    protocol  = "udp"
    from_port = var.wg_port
    to_port   = var.wg_port
    cidrs     = ["0.0.0.0/0"]
  }

  dynamic "port_info" {
    for_each = var.wg_alt_ports
    content {
      protocol  = "udp"
      from_port = port_info.value
      to_port   = port_info.value
      cidrs     = ["0.0.0.0/0"]
    }
  }

  port_info {
    protocol  = "tcp"
    from_port = var.proxy_port
    to_port   = var.proxy_port
    cidrs     = ["0.0.0.0/0"]
  }

  dynamic "port_info" {
    for_each = var.proxy_alt_ports
    content {
      protocol  = "tcp"
      from_port = port_info.value
      to_port   = port_info.value
      cidrs     = ["0.0.0.0/0"]
    }
  }

  dynamic "port_info" {
    for_each = var.acme_http_open ? [80] : []
    content {
      protocol  = "tcp"
      from_port = 80
      to_port   = 80
      cidrs     = ["0.0.0.0/0"]
    }
  }

  depends_on = [aws_lightsail_static_ip_attachment.node]
}
