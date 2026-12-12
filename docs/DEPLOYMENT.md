# Deployment Runbook

This is the step-by-step guide to take the portal from "runs on my laptop" to
"live in production" — matching the self-hosted, single-VPS plan in
[`ARCHITECTURE.md`](ARCHITECTURE.md) §8. Everything runs on **one server you
control**; the only external accounts needed are the VPS provider, your
domain registrar, an SMTP relay (for deliverable email), and Razorpay
(regulated — can't be self-hosted).

Code is already on GitHub: **https://github.com/YOU1306/mp-sepaktakraw**
(private repo, pushed from this machine).

Legend: 🧑 = something *you* must do manually (account/money/DNS). 🤖 = already
prepared for you in this repo (`deploy/`, `.github/workflows/`).

---

## 0. What's already done

- 🤖 App code committed and pushed to GitHub (private repo).
- 🤖 `deploy/server-setup.sh` — one-time VPS bootstrap (Nginx, PHP 8.3, MySQL,
  Redis, Certbot, firewall, Supervisor).
- 🤖 `deploy/nginx.conf.template`, `deploy/supervisor-worker.conf.template`.
- 🤖 `deploy/deploy.sh` — pulls latest code, installs deps, builds assets,
  migrates, restarts services. Used for every deploy after the first.
- 🤖 `.env.production.example` — production environment template.
- 🤖 `.github/workflows/tests.yml` — runs the test suite on every push.
- 🤖 `.github/workflows/deploy.yml` — auto-deploys `main` to the server over
  SSH once tests pass (or via manual trigger).

Everything below is what's left, in order.

---

## 1. 🧑 Create the VPS

You chose the "recommended" provider from our earlier discussion — **Hetzner
Cloud** (best price/performance; ~₹500–900/month for a 2 vCPU / 4 GB box).
Note: Hetzner has no India datacenter — pick **Singapore** for the lowest
latency to India (still self-hosted, just not in-country). If low latency to
India is more important to you than price, DigitalOcean's **Bangalore**
region or AWS Lightsail's **Mumbai** region are the alternatives — the
scripts below work identically on any Ubuntu 22.04/24.04 VPS regardless of
provider.

1. Sign up at [hetzner.com/cloud](https://www.hetzner.com/cloud).
2. Create a new **CX22** (or similar, 2 vCPU/4GB) server:
   - Image: **Ubuntu 24.04 LTS**
   - Location: **Singapore**
   - Add your SSH public key (generate one on your laptop if you don't have
     one: `ssh-keygen -t ed25519 -C "mp-sepaktakraw-deploy"`, add the printed
     `.pub` key in the Hetzner UI).
3. Note the server's public IPv4 address — you'll need it below.

## 2. 🧑 Point your domain at the server

You said you own a domain already (I've used the placeholder
`mpsepaktakraw.in` throughout — replace every occurrence with your real one).

At your domain registrar's DNS settings, add:

| Type | Name | Value |
|---|---|---|
| A | `@` | `<server public IP>` |
| A | `www` | `<server public IP>` |

DNS propagation can take a few minutes to a few hours. You can start step 3
while waiting.

## 3. 🧑 Run the one-time server bootstrap

```bash
ssh root@<server-ip>
```

Edit `deploy/server-setup.sh`'s **CONFIG** section first (domain, GitHub repo
URL) — easiest way is to download it directly:

```bash
curl -fsSL https://raw.githubusercontent.com/YOU1306/mp-sepaktakraw/main/deploy/server-setup.sh -o server-setup.sh
nano server-setup.sh   # set DOMAIN and GIT_REPO at the top
bash server-setup.sh
```

This installs Nginx, PHP 8.3-FPM, MySQL, Redis, Composer, Node.js, Certbot,
Supervisor, sets up the firewall (`ufw`) and `fail2ban`, creates a non-root
`deploy` user, and prints out the **auto-generated DB and Redis passwords at
the end — copy them somewhere safe immediately**, they are not shown again.

Partway through, since the repo is **private**, the script will generate an
SSH key for the `deploy` user and pause with:

```
ACTION NEEDED: add this as a GitHub Deploy Key ...
```

Copy the printed public key, go to **github.com/YOU1306/mp-sepaktakraw →
Settings → Deploy keys → Add deploy key**, paste it in (leave "Allow write
access" unticked — read-only is all a deploy needs), save, then press Enter
in the terminal to let the script continue and clone the repo.

> Since the deploy user was cloned via SSH from `root`'s `authorized_keys`,
> you should already be able to `ssh deploy@<server-ip>` with the same key.
> If not, copy your public key into `/home/deploy/.ssh/authorized_keys`
> manually.

## 4. 🧑 Configure the `.env` file

```bash
ssh deploy@<server-ip>
cd /var/www/mp-sepaktakraw
cp .env.production.example .env
nano .env
```

Fill in:
- `APP_URL` — your real domain, `https://...`
- `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` — from step 3's output
- `REDIS_PASSWORD` — from step 3's output
- `MAIL_*` — see step 5 (SMTP relay)
- `RAZORPAY_*` — see step 6 (test keys for now)
- `SUPER_ADMIN_EMAIL` / `SUPER_ADMIN_PASSWORD` — the very first Super Admin
  account. The password must contain at least 12 characters with upper-case,
  lower-case, number and symbol characters. The first deploy fails if either
  value is missing or invalid, and the account is forced to change it on its
  first login. After that password has been changed, remove
  `SUPER_ADMIN_PASSWORD` from `.env`; normal redeployments do not require it.

## 5. 🧑 Set up the SMTP relay (email deliverability)

You chose to set up a free-tier relay. **Brevo** (formerly Sendinblue) is
recommended — 300 free emails/day, good inbox deliverability:

1. Sign up at [brevo.com](https://www.brevo.com/) (free plan is fine).
2. Verify your sending domain (or sender email) per Brevo's instructions —
   this usually means adding a couple of DNS TXT/CNAME records at your
   registrar (same place as step 2).
3. In Brevo, go to **SMTP & API → SMTP** to get your credentials.
4. Put them in `.env`:
   ```
   MAIL_MAILER=smtp
   MAIL_HOST=smtp-relay.brevo.com
   MAIL_PORT=2525
   MAIL_USERNAME=<your Brevo login email>
   MAIL_PASSWORD=<your Brevo SMTP key>
   MAIL_ENCRYPTION=tls
   MAIL_SCHEME=smtp
   MAIL_FROM_ADDRESS="noreply@yourdomain.in"
   ```
   DigitalOcean blocks the standard outbound SMTP ports on many Droplets;
   Brevo's port 2525 provides the same STARTTLS delivery without that block.
5. In Brevo's domain-authentication screen, publish every required **SPF**
   and **DKIM** DNS record and wait until Brevo reports them as authenticated.
6. Publish a DMARC TXT record for the sending domain. Start with reporting,
   inspect reports, then move to enforcement:
   ```
   _dmarc.yourdomain.in TXT "v=DMARC1; p=quarantine; rua=mailto:dmarc@yourdomain.in; adkim=s; aspf=s"
   ```
   Move to `p=reject` after legitimate Brevo mail consistently passes SPF and
   DKIM. Use an inbox that actually receives and reviews DMARC reports.
7. Send credentials and password-reset links only from the verified official
   domain. Never ask users to reply with passwords, OTPs, Aadhaar data or
   recovery codes. Publish the official login URL on the public website and
   in every account email.

The application enforces HTTPS and the configured `APP_URL` host in production
when `SECURITY_ENFORCE_HTTPS=true` and
`SECURITY_ENFORCE_CANONICAL_HOST=true`. Confirm these only after DNS, TLS and
the final domain are working, or the site will intentionally reject other
hosts.

## 5b. 🧑 Set up optional SMS (MSG91) and Aadhaar Secure QR verification

Mobile OTP is currently disabled: registration validates only the 10-digit
Indian mobile-number format, while email OTP remains mandatory. Aadhaar Secure
QR needs its public signing certificate before it can be offered.

1. **MSG91 account + DLT registration** (optional until mobile OTP is approved):
   - Sign up at [msg91.com](https://msg91.com/).
   - Complete **DLT registration** (entity + sender ID + templates) — this is
     a one-time regulatory requirement from TRAI for sending SMS to Indian
     mobiles, roughly ₹6,000 one-time, handled through MSG91's dashboard.
     Without it, SMS sending will fail/be blocked once you leave test mode.
   - Register a 6-character sender ID (the repo defaults to `MPSTKW` in
     `.env.production.example` — change if already taken).
   - Get your **Auth Key** from MSG91 → API → Auth Key, put it in `.env`:
     ```
     MSG91_AUTH_KEY=<your auth key>
     PHONE_OTP_ENABLED=false
     MSG91_SENDER_ID=MPSTKW
     ```
   - Keep `PHONE_OTP_ENABLED=false` until DLT templates and production SMS
     delivery have been approved and tested.
   - If `MSG91_AUTH_KEY` is left blank, `SmsService` runs in test mode (OTPs
     are logged, not actually sent) — fine for demoing, not for real users.

2. **Aadhaar Secure QR offline verification**:
   - Run `bash deploy/install-uidai-certificate.sh` as the deploy user. The
     script downloads the certificate only from UIDAI's HTTPS host, verifies
     its pinned SHA-256 fingerprint, and refuses to install a mismatch.
   - Configure the paths and same pinned fingerprint in `.env`:
     ```
     AADHAAR_OFFLINE_CERTIFICATES=/var/www/mp-sepaktakraw/resources/certificates/uidai_offline_publickey_2026.cer
     AADHAAR_OFFLINE_CERTIFICATE_FINGERPRINTS=E0304B9E61EE3640ECDDAE2DB4B617F2E2678F57DBC2826C2F86AC5C04F277DF
     ```
   - The deployment readiness check fails if the file is absent, unreadable,
     expired, not yet valid, or does not match a pinned fingerprint. Applicants
     can still choose the alternate government-ID/manual-review path.
   - Keep prior UIDAI certificates as comma-separated paths if old printed
     Aadhaar documents must remain verifiable. Never disable signature checks.
   - Before launch, scan at least one real PVC-card/e-Aadhaar Secure QR on the
     deployed server. Do not save that resident's QR payload as a test fixture.

## 6. Razorpay — configure keys (integration is complete)

The gateway code path is finished:

- Server creates a Razorpay order via `PaymentService::createOrder()` when
  `RAZORPAY_KEY` + `RAZORPAY_SECRET` are set; otherwise it stays in local
  **test mode** (one-click simulate pay, no gateway call).
- Checkout.js is wired on registration (`resources/views/registration/payment.blade.php`)
  and membership renewal (`resources/views/membership/checkout.blade.php`).
- Browser callback HMAC is verified in `PaymentController::process()` and
  `MembershipController::confirm()` before `markPaid()`.
- Authoritative confirmation is `POST /webhooks/payment` (`WebhookController`),
  CSRF-exempt, signature-checked with `RAZORPAY_WEBHOOK_SECRET` over the raw body.
- `markPaid()` is idempotent (row lock) so browser callback + webhook cannot
  double-extend membership or double-notify reviewers.

**Local / demo:** leave `RAZORPAY_KEY` / `RAZORPAY_SECRET` /
`RAZORPAY_WEBHOOK_SECRET` blank. Fees from `SettingSeeder` still apply; the
payment page shows a Test Mode button.

**Before charging real money:**

1. Get **test** API keys from
   [dashboard.razorpay.com](https://dashboard.razorpay.com/) (Test Mode
   toggle → **Settings → API Keys**). Put them in `.env` as `RAZORPAY_KEY`
   and `RAZORPAY_SECRET`.
2. Create a webhook pointing at `https://yourdomain.in/webhooks/payment` for
   event `payment.captured`. Copy the webhook secret into
   `RAZORPAY_WEBHOOK_SECRET`.
3. Run a full test payment (card `4111 1111 1111 1111`, any future expiry/CVV)
   and confirm registration → Checkout → success page → webhook → under_review
   (and membership renew → Checkout → dashboard).
4. **Going live:** complete Razorpay KYC, switch the dashboard to Live Mode,
   swap the three `RAZORPAY_*` values, keep non-zero fees in Settings — no
   further code changes needed.

## 7. 🧑 First deploy

```bash
cd /var/www/mp-sepaktakraw
bash deploy/deploy.sh --first-run
```

This audits and installs dependencies, validates all security-critical
production settings and the UIDAI certificate, verifies the scheduler, builds
frontend assets, runs migrations **and** seeders (including the Super Admin
account), and links storage. It stops without migrating if a readiness check
fails.

## 8. 🧑 Issue the SSL certificate

Once DNS (step 2) has propagated:

```bash
sudo certbot --nginx -d yourdomain.in -d www.yourdomain.in -m admin@yourdomain.in --agree-tos --redirect
```

Certbot edits the Nginx config to serve HTTPS and auto-renews every 90 days
via a systemd timer it installs — no further action needed.

Visit `https://yourdomain.in` — the portal should now be live.

## 9. 🧑 Wire up GitHub Actions for auto-deploy

So every push to `main` (once tests pass) deploys automatically:

1. In your GitHub repo → **Settings → Environments** → create an environment
   named `production` (lets you optionally require manual approval later).
2. **Settings → Secrets and variables → Actions** → add these repository (or
   environment) secrets:

   | Secret | Value |
   |---|---|
   | `SSH_HOST` | your server's IP or domain |
   | `SSH_USER` | `deploy` |
   | `SSH_PRIVATE_KEY` | the **private** key matching the deploy user's `authorized_keys` (generate a dedicated deploy key, don't reuse your personal one — `ssh-keygen -t ed25519 -f deploy_key -C "github-actions"`, add `deploy_key.pub` to the server's `/home/deploy/.ssh/authorized_keys`, paste `deploy_key` contents here) |
   | `SSH_PORT` | `22` |
   | `APP_DIR` | `/var/www/mp-sepaktakraw` |

3. Push anything to `main` (or re-run the "Tests" workflow manually) — the
   "Deploy" workflow triggers automatically once tests pass, SSHes in, and
   runs `deploy/deploy.sh`.

From here on: **`git push origin main`** (after tests pass locally) is your
entire deploy process.

## 10. 🧑 Post-launch hardening checklist

- [ ] Log into the site as Super Admin and **change the seeded password**.
- [ ] Confirm `APP_DEBUG=false` and `APP_ENV=production` in `.env`.
- [ ] Set up daily backups (`crontab -e` as `deploy`):
  ```cron
  0 2 * * * mysqldump -u mp_sepaktakraw -p'<password>' mp_sepaktakraw | gzip > /var/backups/mp_sepaktakraw-$(date +\%F).sql.gz
  ```
  Copy backups off the box periodically (e.g. `rclone`/`scp` to another
  machine or free-tier object storage) — a backup that only lives on the
  server it's backing up isn't a real backup.
- [ ] Test the password-reset and registration-approval emails actually land
  in an inbox (not spam) — Brevo's dashboard shows delivery status.
- [ ] Before enabling `PHONE_OTP_ENABLED=true`, confirm MSG91 DLT registration
  and templates are approved and test delivery to your own phone.
- [ ] Confirm trusted UIDAI certificate paths are in place and at least one
  real Aadhaar Secure QR scan shows "✓ UIDAI Secure QR verified offline" in
  admin review. Do not retain the real QR payload as a test fixture.
- [ ] Run a full Razorpay **test-mode** payment end to end (card
  `4111 1111 1111 1111`, any future expiry/CVV) to confirm registration →
  Checkout → webhook → under_review, and membership renew → Checkout →
  dashboard, before going live with real money.
- [ ] When ready for real payments: complete Razorpay KYC, flip to live
  keys, confirm fee amounts in Settings, and do one small real
  transaction yourself to confirm.
- [ ] Optional (Tier 1 in `ARCHITECTURE.md`): put the free tier of
  **Cloudflare** in front of the domain for CDN/WAF/DDoS protection once
  traffic grows — not required to launch.

---

## Redeploying / rolling back

- **Normal deploy:** `git push origin main` (CI runs tests, then deploys).
- **Manual deploy from the server:** `cd /var/www/mp-sepaktakraw && bash deploy/deploy.sh`
- **Rollback:** on the server, `git log --oneline` to find the last good
  commit, then `git checkout <sha> -- .` or `git reset --hard <sha>` followed
  by `bash deploy/deploy.sh` (skip `--first-run`; migrations are additive so
  this is safe unless the bad commit also included a destructive migration —
  check before rolling back across a migration boundary).
