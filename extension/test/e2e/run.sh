#!/usr/bin/env bash
# End-to-end test: real Chromium + this extension + Laravel API (TEST database) + the real ashlab-proxy gateway.
#   extension/test/e2e/run.sh
# Needs: php + backend deps, the test database (.env.testing), go-built node/bin/ashlab-proxy, openssl,
# Playwright with Chromium (npm i in extension/, npx playwright install chromium), internet access (example.com).
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
EXT=$(cd "$HERE/../.." && pwd)
ROOT=$(cd "$EXT/.." && pwd)
OUT=$HERE/out
rm -rf "$OUT"; mkdir -p "$OUT"
API_PORT=${E2E_API_PORT:-8099}
pids=()
cleanup() {
  for p in "${pids[@]}"; do kill "$p" 2>/dev/null || true; done
  pkill -f "[-]S 127.0.0.1:$API_PORT " 2>/dev/null || true  # artisan serve's child "php -S" process
}
trap cleanup EXIT
for port in "$API_PORT" 8443 9101; do
  if (exec 3<>"/dev/tcp/127.0.0.1/$port") 2>/dev/null; then echo "port $port is already in use; stop the old process first" >&2; exit 1; fi
done

echo "==> Test build of the extension"
node "$EXT/scripts/build.mjs" --api "http://127.0.0.1:$API_PORT" --out dist-test >/dev/null

echo "==> API on the test database"
cd "$ROOT/backend"
export APP_ENV=testing
KEY=$(php artisan tinker --execute='echo App\Services\ProxyTokens::generateSecretHex();' </dev/null | tail -1)
export ASHLAB_PROXY_SIGNING_KEY=$KEY ASHLAB_VERIFY_NETWORK_PROBES=false E2E_OUT=$OUT
php artisan migrate:fresh --force --seeder='Database\Seeders\RolesSeeder' --seed >/dev/null
php artisan tinker --execute="require '$HERE/seed.php';" </dev/null >/dev/null
PUB=$(php artisan tinker --execute='echo App::make(App\Services\ProxyTokens::class)->verifyKeys()[0];' </dev/null | tail -1)
php artisan serve --host=127.0.0.1 --port="$API_PORT" >"$OUT/api.log" 2>&1 & pids+=($!)

echo "==> Proxy gateway (self-signed certificate)"
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 1 -subj "/CN=gb-lon-01.vpn.ashlabtech.ng" \
  -addext "subjectAltName=DNS:gb-lon-01.vpn.ashlabtech.ng" -keyout "$OUT/proxy.key" -out "$OUT/proxy.pem" 2>/dev/null
printf 'blocked-e2e.example\n' >"$OUT/malware.txt"   # Threat Protection list (category "malware")
cat >"$OUT/proxy-state.json" <<JSON
{"server_id":"gb-lon-01","enabled":true,"verify_keys":["$PUB"],"revoked_jtis":[],"revoked_subjects":[],"blocklist_files":{"malware":"$OUT/malware.txt"}}
JSON
cat >"$OUT/proxy.json" <<JSON
{"listen":"127.0.0.1:8443","cert_file":"$OUT/proxy.pem","key_file":"$OUT/proxy.key","state_file":"$OUT/proxy-state.json","admin_listen":"127.0.0.1:9101"}
JSON
"$ROOT/node/bin/ashlab-proxy" -config "$OUT/proxy.json" >"$OUT/proxy.log" 2>&1 & echo $! >"$OUT/proxy.pid"; pids+=($(cat "$OUT/proxy.pid"))

for _ in $(seq 50); do curl -sf "http://127.0.0.1:$API_PORT/up" >/dev/null && curl -sf http://127.0.0.1:9101/healthz >/dev/null && break; sleep 0.2; done

echo "==> Browser"
cd "$EXT"
E2E_OUT=$OUT E2E_EXT="$EXT/dist-test/unpacked" E2E_BACKEND="$ROOT/backend" node "$HERE/browser.mjs"
