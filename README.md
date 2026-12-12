# Clientlix

Billing and client management by Medialix: invoices, payments, orders, domains, hosting
accounts and support tickets in one client area.

- **Documentation:** [clientlix.medialix.in/docs](https://clientlix.medialix.in/docs/)
- **Support:** [info@medialix.in](mailto:info@medialix.in)

## Features

- **Client area** and an admin area with a sidebar menu, Ctrl+K search and a dashboard, in light
  and dark, left to right and right to left, in 30 languages.
- **Accounts:** authorized users with their own permissions, two-factor sign-in and Google sign-in;
  staff groups with detailed permissions and sign-in security rules.
- **Billing:** invoices with part payments, credit and part refunds, quotes, "prices include tax",
  payment receipts, payment method fees and cancellation requests. Payments through PayU India,
  CCAvenue, Stripe, PayPal and manual gateways, with saved cards that pay invoices on the due date.
- **Hosting and domains:** server managers for Enhance, cPanel/WHM, Plesk, DirectAdmin, CWP and
  HestiaCP; 18 domain registrars with TLD price sync.
- **Support:** tickets with attachments, email-to-ticket, ticket merge and a network status page.
- **Moving in:** imports from FOSSBilling, WHMCS, Upmind, Blesta, ClientExec, Paymenter and HostFact.
- **Security and health:** security hardening and a system health page, built in.
- **Updates:** a daily check of the Clientlix release list on clientlix.medialix.in (it sends
  nothing about your site; System → Update turns it off). Nothing else calls home.

## Requirements

- PHP 8.3, 8.4 or 8.5 (64-bit), with the curl, dom, gd, iconv, intl, json, openssl, pdo_mysql,
  xml and zlib extensions. mbstring and OPcache are recommended.
- MySQL or MariaDB.
- Apache, LiteSpeed or OpenLiteSpeed (they read `.htaccess`), or Nginx.
- Cron, to run the scheduled tasks every five minutes.

## Folders

Only `public/` is a website. Everything else sits beside it, where visitors cannot reach it.

| Folder | What is in it |
| --- | --- |
| `public/` | The website: `index.php`, the installer, built styles and scripts, logos and uploaded brand images. |
| `app/` | The code: `core/` (the framework), `modules/`, `themes/` (page templates), the database schema. |
| `config/` | `config.php` (your settings and passwords) and `config-sample.php`. |
| `storage/` | Cache, logs and private uploads. The web server user must be able to write here. |
| `translations/` | The interface languages. |
| `bin/` | `cron.php` and `console.php`, run from the server only. |
| `vendor/` | Libraries. |

## Installing

1. Create a MySQL or MariaDB database and a user for it.
2. Upload the whole folder (with `vendor/`) to the server, outside any folder the web already serves, for
   example `/home/you/clientlix`. Include the `.htaccess` files: some upload tools skip files whose name
   starts with a dot.
3. Point the domain's **document root at the `public` folder** (`/home/you/clientlix/public`). On Enhance:
   Websites → the site → Advanced → Document root. If your host cannot change the document root, the
   `.htaccess` in the main folder sends every request to `public/` instead (Apache and LiteSpeed only).
4. Open `https://your-domain/install/` and follow the installer.
5. Do the final steps the installer shows: make `config/config.php` read-only and add the cron line, for example:

   ```text
   */5 * * * * php /home/you/clientlix/bin/cron.php
   ```

### Nginx

Nginx does not read `.htaccess`. Point `root` at `public/` and send everything else to `index.php`:

```nginx
root /home/you/clientlix/public;
index index.php;

location ~ /\. { deny all; }
location ~* ^/themes/[^/]+/config/ { deny all; }
location ~* ^/api/client/servicehosting/change_(domain|username) { deny all; }
location / { try_files $uri $uri/ /index.php?$query_string; }
location ~ ^/(index|ipn|install/index|install/install)\.php$ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_pass unix:/run/php/php8.3-fpm.sock;
}
location ~ \.php$ { return 404; }
```

## Going live: security checklist

System → Health checks these and links to each setting.

- **HTTPS only:** install on an `https://` address and keep `security.force_https` at `true` in `config/config.php`.
- **`config.php` read by its owner only:** the installer sets mode 600; if your host refused, run `chmod 600 config/config.php`.
- **A private admin address:** set `admin_area_prefix` in `config/config.php` (for example `/staff-7k2p`) instead of `/admin`.
- **Cron every five minutes**, so emails, invoices, reminders and the security tasks run.
- **Captcha on sign-up and sign-in** (Security → Settings) and two-factor sign-in for every staff member.
- **PHP:** `memory_limit` 256M or more, `display_errors` off, and the shell functions (`exec`, `passthru`, `system`,
  `shell_exec`, `popen`, `proc_open`) in `disable_functions` if nothing else on the server needs them.
- **The release key** (below), so updates install only releases Medialix signed.

## Security features

- **Private admin address:** a new install puts the admin area at a random `/staff-…` address (shown when the
  installer finishes) instead of `/admin`.
- **New sign-in email:** a sign-in from a country or network an account has not used in 90 days emails its owner, with
  a "This was not me" button that signs the account out everywhere, replaces its password and emails a reset link
  (staff locks also go to the Super Administrators). Security → Settings → Sign-in.
- **Session protection:** staff are signed out after 30 minutes without activity and when their network changes;
  clients after a time you set. "Sign out everyone" ends all staff or client sessions at once. Security → Settings →
  Sessions.
- **Audit log:** sign-ins, failed sign-ins, password, two-factor and passkey changes, staff and permission changes,
  settings, extensions and updates, with who, whom, when and the address. Entries are chained, so a change made in the
  database shows up in "Check the log" and in System Health. Filter, export as CSV, keep 30 to 3650 days (365 by
  default). Security → Audit log, Super Administrators only.

## Upgrading

System → Update shows a new release from the Clientlix release list and installs it after backing
up the database and the files it replaces. From the server, as the site's user (never as root):

```bash
php bin/console.php system:update --check
php bin/console.php system:update
```

## Publishing a release (Medialix)

Updates install only a release signed with the Medialix release key, so a changed release feed or archive on
clientlix.medialix.in cannot put code on a site. You need PHP 8.3 or newer with the sodium and zip extensions on the
computer that builds releases; the tools are in `release-tools`.

1. Once: `php release-keygen.php <private key file>`. It prints the public key: put it in `config/config.php` of every
   site as `'update' => ['release_key' => '…']`. Keep the private key secret and backed up, never on a web server.
2. For each release: raise `Version::CLIENTLIX` in `app/core/Clientlix/Version.php`, then run
   `php release-make.php <clientlix folder> <output folder> <private key file> --notes=notes.md`.
3. Upload `clientlix-<version>.zip` to `https://clientlix.medialix.in/releases/`, then `latest.json` next to it.

## License

Clientlix is released under the Apache 2.0 license; see [LICENSE](LICENSE) and [NOTICE](NOTICE).
