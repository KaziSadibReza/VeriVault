# VeriVault

Secure document management portal for WordPress — client uploads, admin review, private storage & OneDrive sync.

## Features

- **Client Portal** — Branded login/register portal at `/portal/` with OTP & password auth
- **Document Management** — Upload, categorize, review, and approve documents
- **Project Organization** — Assign clients to projects with category-based filing
- **OneDrive Integration** — Three storage modes: Local, Hybrid (Local + OneDrive), Cloud-only
- **Admin Dashboard** — Full management panel inside WP Admin with stats, activity log, and settings
- **Security Hardened** — Rate limiting, timing-safe comparisons, obfuscated config, `.htaccess` protection

## Requirements

- WordPress 6.0+
- PHP 8.0+
- MySQL 5.7+ / MariaDB 10.3+

## Installation

1. Download or clone this repository into `wp-content/plugins/verivault/`
2. Activate the plugin in WordPress Admin → Plugins
3. Go to **VeriVault** in the admin sidebar to configure settings
4. The client portal is available at `yoursite.com/portal/`

> **Note:** If the portal URL returns 404, go to **Settings → Permalinks** and click **Save Changes** to flush rewrite rules.

## Storage Modes

| Mode | Description |
|------|-------------|
| **Local** | Files stored on your server only |
| **Hybrid** | Files stored locally + auto-synced to OneDrive |
| **OneDrive** | Files uploaded directly to OneDrive (no local copy) |

## OneDrive Setup

1. Create an App Registration in [Azure Portal](https://portal.azure.com/#view/Microsoft_AAD_RegisteredApps)
2. Set platform to **Web** with Redirect URI from VeriVault Settings page
3. Copy **Client ID** and **Client Secret Value** into VeriVault Settings
4. Set Tenant ID to `consumers` for personal Microsoft accounts
5. Click **Connect**

## Development

Frontend source is in `frontend/` (React + TypeScript + Vite + SCSS).

```bash
cd frontend
pnpm install
pnpm run dev    # Dev server with HMR
pnpm run build  # Production build → assets/
```

Set `VERIVAULT_DEV_MODE` to `true` in `wp-config.php` for dev server mode.

## Tech Stack

- **Backend:** PHP 8.0+, WordPress REST API, custom DB tables
- **Frontend:** React 18, TypeScript 5, Vite 6, Zustand, Lucide React, SCSS
- **Storage:** Local filesystem + Microsoft Graph API (OneDrive)
- **Auth:** WP cookie/nonce (admin), custom token (portal), OTP via email

## Author

**Kazi Sadib Reza** — [GitHub](https://github.com/KaziSadibReza)

## License

Proprietary. All rights reserved.
