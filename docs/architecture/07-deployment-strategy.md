# 07 — Deployment strategy

## Repository layout (monorepo)
```
ashlab-vpn/
  backend/            Laravel API + admin dashboard
  node/               Go module: cmd/ashlab-agent, cmd/ashlab-proxy, cmd/ashlab-labcp (test control plane)
  infra/terraform/    modules/lightsail-node (ec2-node later), node/ (root module, one S3 state per node)
  infra/scripts/      provision-node.sh, decommission-node.sh
  infra/ansible/      roles/, playbooks/node.yml, control-plane.yml
  apps/mobile/        Flutter app + android/ (Kotlin VpnService) + ios/ (Swift NetworkExtension)
  apps/desktop/       Tauri app + platform tunnel helpers
  apps/extension/     Chrome MV3 extension (TypeScript, Vite)
  docs/               architecture, runbooks, API (OpenAPI)
  tests/e2e/          cross-component tests (network-namespace WG lab: netns-lab.sh)
```

## CI/CD (GitHub Actions)
- Every PR: lint, unit tests, static analysis (PHPStan level 8, golangci-lint, clippy, eslint), secret scan, dependency audit.
- Main branch: build artefacts → sign → deploy to **staging** → e2e suite against a real staging node.
- Production: manual approval → backend deploy (zero-downtime, atomic symlink release + `php artisan migrate --force`,
  backward-compatible migrations only) → agent/gateway staged rollout.
- **Rollback:** backend keeps last 5 releases (switch symlink); agents keep previous binary and auto-revert if the
  health check fails after update; Terraform/Ansible changes are git-reverted and re-applied.

## Secrets
AWS Secrets Manager (or SSM Parameter Store SecureString) for `APP_KEY`, DB creds, access-code HMAC pepper, Paystack/Stripe keys,
proxy-token signing key; GitHub OIDC → AWS role for CI (no static AWS keys). `.env.example` contains names only.

## Client distribution
| Client | Channel |
|--------|---------|
| Android | Google Play (internal → closed → production tracks) + optional signed APK |
| iOS / macOS | TestFlight → App Store (Network Extension entitlement required) |
| Windows | Signed MSI via website, auto-update via Tauri updater (signed) |
| Linux | `.deb` / `.rpm` + apt/yum repo, AppImage |
| Chrome | Chrome Web Store: unlisted beta item → public item; updates via store |

## Production go-live checklist (Phase 10)
Pen test findings fixed · backups restore-tested · alerting verified · status page · privacy policy & ToS
reviewed by a lawyer · abuse contact (abuse@) configured · first batch of access codes issued · if billing is on: payment providers in
live mode with verified webhooks.
