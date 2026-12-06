# 09 — Estimated AWS infrastructure costs

> Indicative figures in USD based on AWS's published Lightsail/EC2 pricing as last known; **verify on the AWS pricing
> pages before budgeting** — prices and transfer allowances vary by region (Mumbai, Sydney, Tokyo and some other APAC
> regions have smaller allowances and higher overage rates).

## Fixed monthly baseline
| Item | Spec | ~USD / month |
|------|------|--------------|
| Control plane | Lightsail 4 GB / 2 vCPU | 24 |
| Managed PostgreSQL | Lightsail standard plan | 15 |
| Ops/monitoring instance | Lightsail 2 GB | 12 |
| Staging (control plane + 1 node) | 2 × small | 17 |
| Backups, snapshots, S3, Route 53 | | ~10 |
| **Subtotal** | | **~78** |

## VPN nodes
| Scenario | Nodes | ~USD / month (bundles only) |
|----------|-------|-----------------------------|
| Launch small: UK, US, DE | 3 × $12 (2 GB, ~3 TB transfer) | 36 |
| All 9 countries (10 nodes, US ×2) | 10 × $12 | 120 |
| All 9, larger bundles | 10 × $44 (8 GB, ~5 TB) | 440 |

## Bandwidth — the real cost driver
- Lightsail counts traffic **in and out** against the allowance, so each 1 GB a customer downloads counts ~2 GB.
- Overage is charged on outbound beyond the allowance at roughly $0.09/GB in US/EU (higher in APAC).
- Typical usage: light user 10–30 GB/month, streaming user 100–300 GB/month.

| Customers | Avg usage | Egress | Overage cost if beyond allowances (~$0.09/GB) |
|-----------|-----------|--------|----------------------------------------------|
| 50 | 50 GB | 2.5 TB | ≈ $0 (within 10-node allowances) |
| 500 | 50 GB | 25 TB | ≈ $1,000–2,000 |
| 5,000 | 50 GB | 250 TB | ≈ $20,000+ |

With billing off (or for free admin-issued codes) **you** pay all of this. If you switch billing on, set plan
prices well above the per-user bandwidth cost: at ~US$4–5 per user per month, AWS egress stops being covered at a
few hundred heavy users. Every free code you hand out adds to the AWS bill;
device limits and per-code usage totals (`usage_daily`) in the dashboard let you see who is using what.
Adding an unmetered-bandwidth provider later (provider abstraction, Phase 2) is the main way to cut this.

## Non-AWS costs
See [00 §C4](00-constraints-and-decisions.md) (developer accounts, code signing, pen test). Payment fees apply only if billing is on: Paystack local cards ~1.5% + ₦100 (capped), international ~3.9% + ₦100;
Stripe ~2.9% + 30¢ plus cross-border fees — verify current rates.
