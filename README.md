# Learnly — Digital Product Store

Frontend design is preserved from the original `index.html`. The demo `api`
object now calls a real PHP/MySQL backend (`api.php`), with an admin panel
at `/admin/`, Razorpay (India) + PayPal (international) checkout, personal
UPI with UTR verification, expiring download links, and email delivery.

- Live: https://something.yourstore247.com
- Repo: `aaziz28075-dot/digital-product-` (main → Hostinger auto-deploy, PHP)
- Full Bengali owner guide: `ADMIN-GUIDE-BN.md`

## Layout

- `index.html` — storefront (clean URLs: `/contact`, `/product/<slug>`, region popup IN/INTL)
- `api.php` — public JSON API + payment webhooks (Razorpay / PayPal)
- `admin/index.php` — admin panel (setup/login/2FA, products, orders, pages, settings)
- `lib.php` — PDO database, settings, SMTP mail, helpers
- `download.php` — signed, expiring, limited download links
- `media.php` — product images, samples, UPI QR (token), screenshots (admin)
- `private/` — server-only config (`config.php`, git-ignored) + storage;
  uploads prefer `~/learnly-private/` outside the document root when writable.

Secrets (DB password, gateway keys, SMTP password) live only on the server
(private config file / database settings) — never in git or chat.
