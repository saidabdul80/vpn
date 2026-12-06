#!/usr/bin/env bash
# Destroy a node's Lightsail instance, static IP and DNS record.
# Disable the node in the control plane first so clients are moved off it.
#   infra/scripts/decommission-node.sh gb-lon-01 eu-west-2 eu-west-2a
set -euo pipefail
NAME=${1:?node name}; REGION=${2:?region}; AZ=${3:?availability zone}
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
TF=${TERRAFORM:-$(command -v terraform || echo "$ROOT/.tools/terraform")}
for v in ASHLAB_KEY_PAIR; do
  [[ -n ${!v:-} ]] || { echo "missing env $v" >&2; exit 1; }
done
# Non-interactive runs (dashboard) set ASHLAB_CONFIRM to the node name.
c=${ASHLAB_CONFIRM:-}
[[ -n $c ]] || read -r -p "Type the node name to confirm destroying $NAME: " c
[[ $c == "$NAME" ]] || { echo "aborted"; exit 1; }
cd "$ROOT/infra/terraform/node"
STATE_DIR=${ASHLAB_TF_STATE_DIR:-/root/.ashlab/terraform-state}; mkdir -p "$STATE_DIR"; chmod 700 "$STATE_DIR"
"$TF" init -input=false -reconfigure -backend-config="path=$STATE_DIR/$NAME.tfstate" >/dev/null
"$TF" destroy -input=false -auto-approve \
  -var "name=$NAME" -var "region=$REGION" -var "availability_zone=$AZ" \
  -var "key_pair_name=$ASHLAB_KEY_PAIR" -var 'ssh_allowed_cidrs=["127.0.0.1/32"]'
