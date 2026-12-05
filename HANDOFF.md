# Paesano’s Reservation Payments — home session

Work directly on my home computer. Get the local staff app running, then work through the remaining staging requirements in README.md. Use the terminal yourself. Preserve existing edits, databases, previews, duplicate-send guards and the reservation book. Keep secrets out of chat, logs, screenshots and Git. Stop before any real send, charge, production change or deployment without fresh approval.

## Start on Windows

Check Git, Docker Desktop with Linux containers, Docker Compose and access to FatherSonOne/paesanos-app. Use Git Credential Manager sign-in if needed. On another OS adapt the paths and shell. Check port 8090 and existing Compose projects and volumes before starting. A clone contains code only. The other PC’s WordPress users, bookings, previews, send guards and credentials do not transfer. Do not replay past requests or import data automatically.

For a new checkout in PowerShell, run each command only if the previous one succeeded.

```powershell
New-Item -ItemType Directory -Force C:\Dev | Out-Null
git clone --branch main https://github.com/FatherSonOne/paesanos-app.git C:\Dev\paesanos-app
Set-Location C:\Dev\paesanos-app
git status -sb
```

If the folder exists, inspect its remote, branch and edits first. Update a clean matching main with a fast-forward only. Read repository instructions, README.md and compose.yaml. Check existing overrides privately for unsafe settings. Never print expanded configuration or use down -v.

```powershell
docker compose config -q
docker compose run --rm dependencies install --no-dev --prefer-dist
docker compose up -d
```

On a fresh site, complete setup at http://localhost:8090 with a unique local administrator login. Let me enter passwords privately. Activate **Paesano’s Reservation Payments** under Plugins. Open http://localhost:8090/wp-admin/admin.php?page=paesanos-payments. Verify “Email preview is on”, PAESANOS_MODE = 'preview', PAESANOS_SEND_EMAIL = boolean true, Paesanos\Reservations\sending_enabled() = false and an inactive example.invalid checkout. Do not submit a booking.

## Optional staff email

Previews work without a key. For the staff button, create a private directory at %LOCALAPPDATA%\Paesanos\secrets restricted to the current Windows user and SYSTEM. Have me save only the Resend key locally as resend-key.txt in UTF-8 without a BOM. Never overwrite an existing key. Keep only that file in the directory. Copy compose.override.example.yaml to the ignored compose.override.yaml if absent, or merge the read-only mount while preserving existing settings. Validate with docker compose config -q, then apply with docker compose up -d --no-deps wordpress. Verify the button is enabled without clicking it.

The button sends real link-free mail only to frankie@paesanositalian.com. Do not resend previous messages or release queued mail.

## Priority before enabling mail

On December 4, 2026 at 8:22 and 8:24 p.m. Eastern, two staff messages were marked delivered and both appeared in Resend Receiving. Frankie reported missing inbox mail. The domain’s root MX preferred receive.forge.rmta.net (0) over Google (1, 5, 10). Other incoming restaurant mail may also have gone to Resend. The earlier one-time test was separately reported Delivered.

Recheck MX and confirm the intended mailbox provider and forwarding rules. Review Resend Receiving privately for missed mail. If Google Workspace hosts the mailboxes, propose removing only the competing Resend root MX and using a separate subdomain for any Resend inbound service. Preserve Google MX, outbound authentication and bounce records. Obtain explicit approval before DNS changes, forwarding or new sends. A DNS change will not recover previously received messages. Verify routing and actual inbox receipt before enabling guest mail.

## Finish safely

1. The 28 offline checks passed before the button was added. The suite was skipped afterward at my request. Before staging, confirm whether to resume offline testing. The command is `cmd /c "docker compose exec -T wordpress php < tests/integration.php"`. Add mocked checks for staff permission, nonce, mode, fixed recipient, no checkout URL and replay protection. Never use real mail for automated checks.
2. Prepare isolated HTTPS staging with its own database, named staff accounts, MFA and scheduled WordPress cron every minute. Keep the local Compose settings out of production.
3. Verify the PAESANOS INC account, test Payment Link and ID, $50 USD amount, checkout field mapping and no-show authorization. Configure test credentials and signed Stripe events per README.md. Start with guest sending off. Use only Stripe test payments after approval.
4. For staging mail, configure the separate booking-mail key, verified sender and signed Resend delivery webhook. Allowlist only Frankie. Get approval before enabling sends. Follow the README acceptance table, including duplicate payments, delayed payments, conflicts and bounces.
5. Report completed work and blockers. Keep live checkout and guest delivery off until staging passes and I explicitly approve production. Use separate live credentials and webhook secrets. Never weaken preview safeguards.
