<?php
// Copy this file to config.php on your server and fill in your private credentials.
define('RESELLER_API_KEY', '');
define('API_BASE_URL', 'https://your-platform.example');
define('MARKUP_PERCENT', 10);
define('SITE_TITLE', 'My Reseller Store');
define('BUSINESS_NAME', 'My Reseller Store');
define('LOGO_URL', '');
define('DB_PATH', __DIR__ . '/data/reseller.sqlite');
define('SPRINTPAY_ENABLED', false);
define('SPRINTPAY_MERCHANT_ID', '');
define('SPRINTPAY_CALLBACK_URL', '');

/*
 * Logspanel Logs API v1 (https://logspanel.com/api-docs/logs)
 *
 * Preferred: set the API key as a server environment variable named LOGSPANEL_API_KEY
 * (and optionally LOGSPANEL_API_BASE_URL). Environment variables win over these constants.
 * An admin can also save the key from Admin -> Logspanel, where it is stored server-side
 * in the database and never displayed again.
 *
 * Never commit a real key. Leave these blank in version control.
 */
define('LOGSPANEL_API_KEY', '');
define('LOGSPANEL_API_BASE_URL', 'https://logspanel.com/api/v1');
