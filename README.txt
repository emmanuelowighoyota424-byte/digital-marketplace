RESELLER MINI-SITE
==================

1. Copy config.sample.php to config.php
2. Edit config.php:
   - RESELLER_API_KEY: Your API key (from the platform or your reseller dashboard)
   - API_BASE_URL: The platform URL (e.g. https://loggsplug.online) with no trailing slash
   - MARKUP_PERCENT: Your selling margin (e.g. 10 for 10%)
   - SITE_TITLE / BUSINESS_NAME: Your store name
   - LOGO_URL: Optional URL or path to your logo image
   - For end-user wallet funding: set SPRINTPAY_* keys if you use SprintPay (see below).

CALLBACK URL (SprintPay / e_fund)
- When this folder is your document root (e.g. php -S localhost:9091 -t reseller-site), use:
  https://your-domain/fund_callback.php   (no "reseller-site" in path)
- When the main Laravel app serves the callback (same domain as main site), use:
  https://your-domain/reseller-site/fund_callback
3. Upload this folder to your server (PHP with curl, PDO SQLite enabled).
   Required structure: keep the includes/ folder and its files (head.php, header.php, footer.php).
   If you see "Failed to open stream ... includes/head.php", the includes/ directory was not uploaded or is in the wrong place.
4. Ensure config.php is not publicly readable; keep it outside the web root if possible.

SETTLEMENT ACCOUNT
- Set your settlement account in the main platform Reseller dashboard (or via API PUT /api/reseller/settlement-account).
- End-of-day sales will be settled to that account.

ADMIN PANEL
- Visit /admin/ (or admin/ on your server). Requires DB_PATH to be set.
- First visit: set an admin password (min 8 characters). You log in as Admin.
- Admin: can set markup %, upload logo, manage site/SprintPay, set optional Reseller password, and see markup change requests on the dashboard.
- Reseller: if Admin sets a "Reseller password", that user can log in to admin with read-only markup (view only). Reseller can request a markup change via "Request markup"; Admin sees requests on the dashboard and can update markup in Settings.
- Site & SprintPay: edit site title, business name, upload logo or set logo URL, extra amount; Admin only can set markup %. Upload logo saves to uploads/ in the reseller-site folder.
- Users: list registered users with email, name, wallet balance, join date.
- Orders: list order history (recorded when customers place orders on the store).
- Settings stored in the SQLite DB override config.php. API key and API_BASE_URL stay in config.php only.

END-USER FEATURES (optional)
- Your customers can Register, Login, view Profile and Wallet.
- They can fund their wallet via SprintPay (configure in Admin or config.php and your callback URL).
- Purchases can deduct from their local wallet; the mini-site calls the platform Reseller API to place orders.

SCHEDULED RECONCILIATION (recommended)
- Pending Logspanel purchases are only confirmed when an order page or the admin panel is loaded. Run the worker
  so they are reconciled even when no one visits the store:

    */5 * * * * cd /path/to/site && /usr/bin/php bin/logspanel_reconcile.php --limit=25 >> /var/log/logspanel-reconcile.log 2>&1

  (Add MAILTO=you@example.com above the line, or append "|| /usr/bin/mail -s 'Logspanel reconcile failed' you@example.com",
  to be alerted when it fails.)
- It checks only orders whose next_check_at is due, at most --limit per run (default 25, maximum 50), and takes a
  lock file so overlapping runs skip instead of double-polling. Running it every minute is safe; every 5 minutes is typical.
- Exit codes: 0 = every due order is completed, refunded, or still legitimately pending at the provider;
  1 = at least one order could not be confirmed (API/transport error, unusable provider status, provider has no
  record, or the order reached the 3-replay cap and needs manual review in Admin -> Logspanel);
  3 = configuration problem (no config.php, no database, or no API key) — nothing was polled.
- It never places a new purchase except by replaying an order's stored idempotency key, and never refunds an
  order whose provider outcome is unknown. The API key is never printed.
- Same job as a systemd timer (e.g. /etc/systemd/system/logspanel-reconcile.service + .timer):

    [Service]
    Type=oneshot
    WorkingDirectory=/path/to/site
    ExecStart=/usr/bin/php bin/logspanel_reconcile.php --limit=25

    [Timer]
    OnBootSec=2min
    OnUnitActiveSec=5min

- Manual run: php bin/logspanel_reconcile.php --help

API ENDPOINTS USED
- GET {API_BASE_URL}/api/reseller/products (header: X-Api-Key)
- POST {API_BASE_URL}/api/reseller/order (header: X-Api-Key, body: product_id, qty)
- PUT {API_BASE_URL}/api/reseller/settlement-account (header: X-Api-Key, body: settlement_account)
