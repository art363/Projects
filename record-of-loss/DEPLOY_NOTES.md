# Record of Loss — Liquid Web Deployment Notes

## Files to upload

Upload both files to the same directory inside `public_html/` on Liquid Web:

```
public_html/intake/
├── record_of_loss.html
└── submit.php
```

Pick whatever path you want for the URL — e.g. `https://blueprint-claims.com/intake/record_of_loss.html`.

## Before going live

1. **Verify `noreply@blueprint-claims.com` is a valid sender on the server.**
   In cPanel → Email Accounts, create `noreply@blueprint-claims.com` (or pick an existing mailbox). If you use a different address, edit `INTAKE_FROM` at the top of `submit.php`.

2. **Test the mail flow.** Open `record_of_loss.html` in a browser, fill out a quick test, click Send. Check that `LOR@blueprint-claims.com` receives it with photo attachments.

3. **If `mail()` fails** (no email arrives, no bounce), Liquid Web's Postfix likely needs SMTP auth. Replace the `mail()` call at the bottom of `submit.php` with PHPMailer + SMTP credentials from your Google Workspace account. I can do this swap when needed — just say the word.

4. **HTTPS.** Make sure the page is only reachable over `https://`. In Liquid Web, enable AutoSSL or install Let's Encrypt for the domain. Add an HTTP→HTTPS redirect in `.htaccess`:
   ```apache
   RewriteEngine On
   RewriteCond %{HTTPS} off
   RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
   ```

5. **Lock down the rate-limit dir.** `submit.php` writes throttle files to `sys_get_temp_dir()/rol-ratelimit`. On Liquid Web cPanel this is per-user and outside webroot — nothing to do.

## What's protected

- **PII at rest:** form clears localStorage after send and after 30 min idle
- **PII in transit:** HTTPS POST to `submit.php` (no `mailto:` exposure)
- **Photo metadata:** EXIF (incl. GPS) stripped client-side before upload
- **Abuse:** honeypot + 10 submissions/hour/IP rate limit
- **Third-party leaks:** Google Fonts removed; system fonts only

## What's NOT protected (deferred)

- **No login.** Anyone with the URL can submit. The honeypot + rate limit deter casual bots, not a determined attacker. Add Google Workspace SSO when you're ready.
- **GPS reverse geocoding still hits OpenStreetMap** when adjusters use the 📍 button on the property address field. Swap for Google Maps Geocoding API when you have an API key.
- **Speech-to-text dictation still routes audio through Google** (browser API). Disable in production or add a one-time disclosure.

## Demo / sample data

The "Fill sample data" button is hidden by default. To show it (for screenshots or training), open the URL with `?demo=1`:

```
https://blueprint-claims.com/intake/record_of_loss.html?demo=1
```
