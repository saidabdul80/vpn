#!/usr/bin/env bash
# End-to-end test of the Ashlab node stack using Linux network namespaces.
# Runs the real ashlab-agent, ashlab-proxy, kernel WireGuard and the production
# nftables ruleset (rendered from the Ansible template) against ashlab-labcp.
#
#   ash-cli  (client)  192.0.2.2 ──veth── 192.0.2.1  ash-srv (VPN node)  198.51.100.1 ──veth── 198.51.100.2  ash-inet ("internet")
#
# Requires root, kernel WireGuard, nft, curl, python3, and built binaries in node/bin.
# Only network namespaces are created; the host's own network is not touched.
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
BIN=$ROOT/node/bin
ANSIBLE=${ANSIBLE:-$ROOT/.tools/venv/bin/ansible}
LAB=$(mktemp -d "${TMPDIR:-/tmp}/ashlab-lab.XXXXXX")
P=ashlab-e2e
SRV=$P-srv CLI=$P-cli INET=$P-inet
PIDS=()
PASS=0 FAIL=0

cleanup() {
  for p in "${PIDS[@]:-}"; do kill "$p" 2>/dev/null || true; done
  for n in $SRV $CLI $INET; do ip netns del "$n" 2>/dev/null || true; done
  if [[ $FAIL -eq 0 ]]; then rm -rf "$LAB"; else echo "lab dir kept for inspection: $LAB"; fi
}
trap cleanup EXIT

ok()   { echo "  PASS  $*"; PASS=$((PASS+1)); }
bad()  { echo "  FAIL  $*"; FAIL=$((FAIL+1)); }
check() { local name=$1; shift; if "$@"; then ok "$name"; else bad "$name"; fi; }
srv()  { ip netns exec $SRV "$@"; }
cli()  { ip netns exec $CLI "$@"; }
inet() { ip netns exec $INET "$@"; }
hb()   { python3 -c "import json,sys;print(json.load(open('$LAB/cp/heartbeat.json')).get('$1'))" 2>/dev/null || echo none; }
applied() { python3 -c "import json;print(json.load(open('$LAB/agent/state.json'))['revision'])" 2>/dev/null || echo none; }
wait_rev() { # wait until the agent has applied revision $1 to the kernel; prints seconds taken
  local start=$(date +%s.%N)
  for _ in $(seq 1 100); do [[ "$(applied)" == "$1" ]] && { python3 -c "print(round($(date +%s.%N)-$start,2))"; return 0; }; sleep 0.1; done
  return 1
}
desired() { # desired <revision> <peers-json> <revoked-subjects-json>
  cat > "$LAB/cp/desired.json.tmp" <<EOF
{"revision": $1, "peers": $2, "proxy": {"enabled": true, "revoked_jtis": [], "revoked_subjects": ${3:-[]}}}
EOF
  mv "$LAB/cp/desired.json.tmp" "$LAB/cp/desired.json"
}
tunnel_get() { cli curl -s --max-time "${2:-4}" "http://$1:8080/" 2>/dev/null; }

echo "== setup (lab dir $LAB)"
for b in ashlab-agent ashlab-proxy ashlab-labcp; do [[ -x $BIN/$b ]] || { echo "missing $BIN/$b; build first"; exit 1; }; done
mkdir -p "$LAB/cp" "$LAB/agent"
for n in $SRV $CLI $INET; do ip netns add $n; ip -n $n link set lo up; done
ip link add s-cli netns $SRV type veth peer name c-srv netns $CLI
ip link add s-inet netns $SRV type veth peer name i-srv netns $INET
srv ip addr add 192.0.2.1/24 dev s-cli;       srv ip link set s-cli up
srv ip addr add 198.51.100.1/24 dev s-inet;   srv ip link set s-inet up
cli ip addr add 192.0.2.2/24 dev c-srv;       cli ip link set c-srv up
inet ip addr add 198.51.100.2/24 dev i-srv;   inet ip link set i-srv up
# A fake "cloud metadata" endpoint reachable from the node, to prove clients cannot reach it.
inet ip addr add 169.254.169.254/32 dev i-srv
srv ip route add 169.254.169.254/32 dev s-inet
srv sysctl -qw net.ipv4.ip_forward=1

echo "== firewall: render production template and load it into the node namespace"
"$ANSIBLE" localhost -c local -m ansible.builtin.template \
  -a "src=$ROOT/infra/ansible/roles/firewall/templates/nftables.conf.j2 dest=$LAB/nftables.conf" \
  -e '{"ashlab_wan_interface":"s-inet","ashlab_wg_interface":"wg0","ashlab_wg_subnet":"10.8.0.0/16","ashlab_wg_gateway":"10.8.0.1","ashlab_wg_port":51820,"ashlab_wg_alt_ports":[443],"ashlab_proxy_port":8443,"ashlab_proxy_alt_ports":[443],"ashlab_proxy_user":"","ashlab_acme_http_port_open":false,"ashlab_ssh_allowed_cidrs":["192.0.2.2/32"],"ashlab_public_ipv4":"203.0.113.99"}' >/dev/null 2>&1
check "nftables ruleset loads" srv nft -f "$LAB/nftables.conf"

echo "== services"
ip netns exec $INET "$BIN/ashlab-labcp" echo --listen 0.0.0.0:8080 >/dev/null 2>&1 & PIDS+=($!)
echo "enroll-$(head -c16 /dev/urandom | od -An -tx1 | tr -d ' \n')" > "$LAB/cp/enroll-token"
cp "$LAB/cp/enroll-token" "$LAB/agent-token"
desired 1 '[]'
ip netns exec $SRV "$BIN/ashlab-labcp" serve --dir "$LAB/cp" --listen 127.0.0.1:9443 --enroll-token-file "$LAB/cp/enroll-token" >"$LAB/labcp.log" 2>&1 & LABCP=$!; PIDS+=($LABCP)
for _ in $(seq 50); do [[ -f $LAB/cp/ca.pem ]] && srv bash -c "exec 3<>/dev/tcp/127.0.0.1/9443" 2>/dev/null && break; sleep 0.1; done

cat > "$LAB/agent.json" <<EOF
{"control_plane_url":"https://127.0.0.1:9443/agent/v1","server_ca_file":"$LAB/cp/ca.pem","data_dir":"$LAB/agent",
 "interface":"wg0","proxy_state_file":"$LAB/proxy-state.json","proxy_usage_url":"http://127.0.0.1:9101/usage",
 "services":[],"heartbeat_seconds":5,"poll_wait_seconds":5}
EOF

echo "== enrollment"
check "agent enrolls with one-time token" srv "$BIN/ashlab-agent" enroll --config "$LAB/agent.json" --token-file "$LAB/agent-token"
check "agent deleted its token file" test ! -e "$LAB/agent-token"
check "private keys are mode 0600" bash -c "[[ \$(stat -c %a $LAB/agent/wg.key) == 600 && \$(stat -c %a $LAB/agent/agent.key) == 600 ]]"
grep -q . "$LAB/cp/enroll-token" 2>/dev/null && bad "control plane kept token" || ok "control plane consumed token"
echo "not-the-token" > "$LAB/reuse-token"
if srv "$BIN/ashlab-agent" enroll --force --config "$LAB/agent.json" --token-file "$LAB/reuse-token" >/dev/null 2>&1; then bad "re-enroll with bogus token rejected"; else ok "re-enroll with bogus token rejected"; fi

ip netns exec $SRV "$BIN/ashlab-agent" run --config "$LAB/agent.json" >"$LAB/agent.log" 2>&1 & AGENT=$!; PIDS+=($AGENT)
check "agent applies initial state" wait_rev 1 >/dev/null
SRV_PUB=$(cat "$LAB/cp/node-wg.pub")

echo "== WireGuard tunnel"
read -r CLI_PRIV CLI_PUB < <("$BIN/ashlab-labcp" genkey)
desired 2 "[{\"public_key\":\"$CLI_PUB\",\"allowed_ips\":[\"10.8.0.2/32\"]}]"
if t=$(wait_rev 2); then ok "peer added on node in ${t}s"; else bad "peer added on node"; fi
cli "$BIN/ashlab-labcp" client-up --iface wgc --private "$CLI_PRIV" --address 10.8.0.2/32 --peer "$SRV_PUB" \
  --endpoint 192.0.2.1:51820 --route 198.51.100.0/24
cli ip route add 169.254.169.254/32 dev wgc
EXIT_IP=$(tunnel_get 198.51.100.2 6 || true)
check "traffic exits via node IP (NAT) [$EXIT_IP]" test "$EXIT_IP" = "198.51.100.1"
check "node itself can reach metadata endpoint (control)" bash -c "[[ \$(ip netns exec $SRV curl -s --max-time 3 http://169.254.169.254:8080/) == 198.51.100.1 ]]"
if tunnel_get 169.254.169.254 3 >/dev/null; then bad "tunnel client blocked from metadata endpoint"; else ok "tunnel client blocked from metadata endpoint"; fi

echo "== proxy gateway (Chrome extension path)"
"$BIN/ashlab-labcp" issue-cert --dir "$LAB/cp" --ip 192.0.2.1 --cert "$LAB/proxy.crt" --key "$LAB/proxy.key"
cat > "$LAB/proxy.json" <<EOF
{"listen":"192.0.2.1:8443","cert_file":"$LAB/proxy.crt","key_file":"$LAB/proxy.key","state_file":"$LAB/proxy-state.json","admin_listen":"127.0.0.1:9101","block_cidrs":[]}
EOF
ip netns exec $SRV "$BIN/ashlab-proxy" --config "$LAB/proxy.json" >"$LAB/proxy.log" 2>&1 & PIDS+=($!)
sleep 1.5
TOK=$("$BIN/ashlab-labcp" mint --dir "$LAB/cp" --sub dev-1)
BADTOK=$("$BIN/ashlab-labcp" mint --dir "$LAB/cp" --sub dev-1 --aud other-node)
PX=(--proxy https://192.0.2.1:8443 --proxy-cacert "$LAB/cp/ca.pem" -s --max-time 5)
check "HTTP via proxy exits via node" bash -c "[[ \$(ip netns exec $CLI curl ${PX[*]} --proxy-user t:$TOK http://198.51.100.2:8080/) == 198.51.100.1 ]]"
check "CONNECT tunnel via proxy" bash -c "[[ \$(ip netns exec $CLI curl -p ${PX[*]} --proxy-user t:$TOK http://198.51.100.2:8080/) == 198.51.100.1 ]]"
check "no token -> 407" bash -c "[[ \$(ip netns exec $CLI curl ${PX[*]} -o /dev/null -w '%{http_code}' http://198.51.100.2:8080/) == 407 ]]"
check "token for another server -> 407" bash -c "[[ \$(ip netns exec $CLI curl ${PX[*]} --proxy-user t:$BADTOK -o /dev/null -w '%{http_code}' http://198.51.100.2:8080/) == 407 ]]"
check "metadata endpoint via proxy -> 403" bash -c "[[ \$(ip netns exec $CLI curl ${PX[*]} --proxy-user t:$TOK -o /dev/null -w '%{http_code}' http://169.254.169.254:8080/) == 403 ]]"

desired 3 "[{\"public_key\":\"$CLI_PUB\",\"allowed_ips\":[\"10.8.0.2/32\"]}]" "[{\"sub\":\"dev-1\",\"before\":$(( $(date +%s) + 60 ))}]"
wait_rev 3 >/dev/null; sleep 1.5
check "revoked device's token -> 407" bash -c "[[ \$(ip netns exec $CLI curl ${PX[*]} --proxy-user t:$TOK -o /dev/null -w '%{http_code}' http://198.51.100.2:8080/) == 407 ]]"

echo "== revocation of a VPN device"
desired 4 '[]'
if t=$(wait_rev 4); then ok "peer removed on node in ${t}s"; else bad "peer removed on node"; fi
if tunnel_get 198.51.100.2 3 >/dev/null; then bad "revoked device can no longer use tunnel"; else ok "revoked device can no longer use tunnel"; fi

echo "== resilience: control plane down + agent restart + interface lost"
desired 5 "[{\"public_key\":\"$CLI_PUB\",\"allowed_ips\":[\"10.8.0.2/32\"]}]"
wait_rev 5 >/dev/null
kill $LABCP 2>/dev/null || true
kill $AGENT; wait $AGENT 2>/dev/null || true
srv ip link del wg0
ip netns exec $SRV "$BIN/ashlab-agent" run --config "$LAB/agent.json" >>"$LAB/agent.log" 2>&1 & PIDS+=($!)
EXIT_IP=""
for _ in $(seq 20); do EXIT_IP=$(tunnel_get 198.51.100.2 2 || true); [[ $EXIT_IP == 198.51.100.1 ]] && break; sleep 1; done
check "tunnel restored from cached state while control plane is down" test "$EXIT_IP" = "198.51.100.1"

echo "== heartbeat privacy"
check "heartbeat has peer counters and proxy usage" python3 -c "
import json; h=json.load(open('$LAB/cp/heartbeat.json'))
assert h['peers_total']>=0 and isinstance(h['peer_counters'],list) and h.get('proxy_usage') is not None"
check "heartbeat never contains client IPs or destinations" bash -c "! grep -Eq '192\.0\.2\.2|198\.51\.100\.2|169\.254' $LAB/cp/heartbeat.json"
check "proxy log contains no destinations" bash -c "! grep -Eq '198\.51\.100\.2|169\.254' $LAB/proxy.log"
check "agent log contains no client IPs" bash -c "! grep -q '192.0.2.2' $LAB/agent.log"

echo
echo "RESULT: $PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
