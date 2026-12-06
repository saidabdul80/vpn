output "name" {
  value = aws_lightsail_instance.node.name
}

output "public_ipv4" {
  value = aws_lightsail_static_ip.node.ip_address
}

output "instance_arn" {
  value = aws_lightsail_instance.node.arn
}
