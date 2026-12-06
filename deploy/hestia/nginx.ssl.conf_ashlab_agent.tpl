# Ashlab VPN — node agent mTLS. Managed by deploy/hestia/setup.sh; do not edit by hand.
# Included inside the vpn.ashlabtech.ng SSL server block by HestiaCP (nginx.ssl.conf_*).

# Ask for (but do not require) a client certificate; browsers without one are unaffected.
ssl_client_certificate __CA_CERT__;
ssl_verify_client optional;
ssl_verify_depth 1;

# Agent API: the verification result, the certificate and a shared secret are set here
# (overwriting anything a client sends). Laravel trusts them only together with the secret.
location ^~ /api/agent/ {
	proxy_ssl_server_name on;
	proxy_ssl_name $host;
	proxy_set_header Host $host;
	proxy_set_header Early-Data $rfc_early_data;
	proxy_set_header X-Real-IP $remote_addr;
	proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
	proxy_set_header X-SSL-Client-Verify $ssl_client_verify;
	proxy_set_header X-SSL-Client-Cert $ssl_client_escaped_cert;
	proxy_set_header X-Ashlab-Proxy-Secret "__PROXY_SECRET__";
	proxy_read_timeout 75s;
	proxy_pass __UPSTREAM__;
}
