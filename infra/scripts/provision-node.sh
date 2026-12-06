#!/usr/bin/env bash
# Provision, configure and enroll one Ashlab VPN node.
#
#   infra/scripts/provision-node.sh gb-lon-01 eu-west-2 eu-west-2a
#
# Required environment:
#   AWS credentials (env vars, profile or SSO)  - never put them in this repo
#   ASHLAB_TF_STATE_BUCKET   S3 bucket for Terraform state
#   ASHLAB_TF_LOCK_TABLE     DynamoDB table for state locking
#   ASHLAB_KEY_PAIR          Lightsail key pair name
#   ASHLAB_SSH_KEY           path to that key pair's private key
#   ASHLAB_SSH_ALLOWED       comma-separated admin CIDRs, e.g. 203.0.113.10/32
#   ASHLAB_ACME_EMAIL        Let's Encrypt contact
#   ASHLAB_ENROLL_TOKEN      one-time node enrollment token from the control plane
# Optional: ASHLAB_BUNDLE (default small_3_0), ASHLAB_TLS_MODE (letsencrypt|selfsigned)
set -euo pipefail

NAME=${1:?node name}; REGION=${2:?region}; AZ=${3:?availability zone}
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
TOOLS=$ROOT/.tools
TF=${TERRAFORM:-$(command -v terraform || echo "$TOOLS/terraform")}
AP=${ANSIBLE_PLAYBOOK:-$(command -v ansible-playbook || echo "$TOOLS/venv/bin/ansible-playbook")}
for v in ASHLAB_TF_STATE_BUCKET ASHLAB_TF_LOCK_TABLE ASHLAB_KEY_PAIR ASHLAB_SSH_KEY ASHLAB_SSH_ALLOWED ASHLAB_ACME_EMAIL ASHLAB_ENROLL_TOKEN; do
  [[ -n ${!v:-} ]] || { echo "missing env $v" >&2; exit 1; }
done
for b in ashlab-agent ashlab-proxy; do
  [[ -x $ROOT/node/bin/$b ]] || { echo "build node binaries first: make -C node build" >&2; exit 1; }
done

WORK=$(mktemp -d); trap 'rm -rf "$WORK"' EXIT
CIDRS_JSON=$(python3 -c 'import json,os;print(json.dumps([c.strip() for c in os.environ["ASHLAB_SSH_ALLOWED"].split(",") if c.strip()]))')

echo "==> Terraform: $NAME in $AZ"
cd "$ROOT/infra/terraform/node"
"$TF" init -input=false -reconfigure \
  -backend-config="bucket=$ASHLAB_TF_STATE_BUCKET" \
  -backend-config="key=nodes/$NAME.tfstate" \
  -backend-config="region=$REGION" \
  -backend-config="dynamodb_table=$ASHLAB_TF_LOCK_TABLE" \
  -backend-config="encrypt=true" >/dev/null
cat > "$WORK/node.tfvars.json" <<JSON
{"name":"$NAME","region":"$REGION","availability_zone":"$AZ","bundle_id":"${ASHLAB_BUNDLE:-small_3_0}",
 "key_pair_name":"$ASHLAB_KEY_PAIR","ssh_allowed_cidrs":$CIDRS_JSON}
JSON
"$TF" apply -input=false -auto-approve -var-file="$WORK/node.tfvars.json"
IP=$("$TF" output -raw public_ipv4)
FQDN=$("$TF" output -raw fqdn)
echo "==> $FQDN = $IP"

echo "==> Waiting for SSH"
for _ in $(seq 60); do
  ssh -i "$ASHLAB_SSH_KEY" -o BatchMode=yes -o ConnectTimeout=5 -o StrictHostKeyChecking=accept-new \
      ubuntu@"$IP" true 2>/dev/null && break
  sleep 5
done

if [[ ${ASHLAB_TLS_MODE:-letsencrypt} == letsencrypt ]]; then
  echo "==> Waiting for DNS ($FQDN -> $IP) before requesting a certificate"
  for _ in $(seq 60); do
    [[ $(python3 -c "import socket,sys;print(socket.gethostbyname(sys.argv[1]))" "$FQDN" 2>/dev/null) == "$IP" ]] && break
    sleep 10
  done
fi

echo "==> Ansible"
cat > "$WORK/hosts.yml" <<YAML
all:
  children:
    vpn_nodes:
      hosts:
        $NAME:
          ansible_host: $IP
          ansible_user: ubuntu
          ansible_ssh_private_key_file: $ASHLAB_SSH_KEY
YAML
cp -r "$ROOT/infra/ansible/inventories/example/group_vars" "$WORK/"
cd "$ROOT/infra/ansible"
"$AP" -i "$WORK/hosts.yml" playbooks/node.yml \
  -e "{\"ashlab_ssh_allowed_cidrs\": $CIDRS_JSON}" \
  -e "ashlab_acme_email=$ASHLAB_ACME_EMAIL" \
  -e "ashlab_tls_mode=${ASHLAB_TLS_MODE:-letsencrypt}" \
  -e "ashlab_public_ipv4=$IP"
# The enrollment token is read by the role from the environment, not passed on the command line.

echo "==> Done: $NAME ($IP). The control plane marks it active after verification passes."
