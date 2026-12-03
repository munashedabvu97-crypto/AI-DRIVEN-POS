# AI-Powered Inventory Management System

yeah another inventory system. started simple, got carried away with features lol. now it has roles, notifications, reservations, a chatbot, and too many things to list.

## Quick Start (Windows, XAMPP)

These steps use the actual project folder at `C:\xampp\htdocs\AI-DRIVEN POS-main`. They start the POS with PHP's built-in web server; MySQL must also be running. Chrome cannot start a stopped web server or database simply by opening a URL.

1. Open the XAMPP Control Panel and start **MySQL**. You do not need to start Apache when using the PHP command below.
2. **Use the existing `inventory_db` database. Do not import `database/inventory_db.sql` over a database that already contains your products or sales.** Import the SQL files only for a brand-new, empty installation, after making sure the database is backed up.
3. Open a VS Code terminal, choose PowerShell, and run:

```powershell
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '3306'
$env:DB_NAME = 'inventory_db'
$env:DB_USER = 'root'
$env:DB_PASSWORD = ''
& 'C:\xampp\php\php.exe' -S 0.0.0.0:8082 -t 'C:\xampp\htdocs\AI-DRIVEN POS-main' 'C:\xampp\htdocs\AI-DRIVEN POS-main\dev_server_router.php'
```

If your MySQL server listens on a different port or requires a password, change `DB_PORT` and `DB_PASSWORD` to the values for your installation. Keep the terminal open while using the POS.

4. On this PC, open **[http://localhost:8082/](http://localhost:8082/)** in Chrome and sign in with your existing account.
5. To stop the web server, return to the terminal and press **Ctrl+C**. MySQL can be stopped from the XAMPP Control Panel when you are finished.

The PHP development server is for local testing and has limited request concurrency. For regular multi-cashier use, use Apache through XAMPP instead, configure Apache's `DocumentRoot` to this project folder, and set the database environment variables for Apache. Do not run the development server on public Wi-Fi or expose it to the internet.

### Open the POS on a phone on the same Wi-Fi

Start the web server with the command above, connect the phone and PC to the same trusted Wi-Fi, and find the PC's current Wi-Fi IPv4 address in Windows by running `ipconfig`. On the phone, visit `http://<PC-WI-FI-IP>:8082/`, replacing the placeholder with the address shown for the PC's Wi-Fi adapter (for example, `http://192.168.1.25:8082/`). The address may change when the PC reconnects to Wi-Fi. If Windows Firewall asks, allow PHP on private networks only. Sign in separately on each device. The development server processes one request at a time, so this setup is best for testing rather than busy checkout use.

The development-server router blocks database dumps, configuration, logs, and project documentation, and requires sign-in to access uploaded files. This is a private POS and sends `noindex` directives; it is intentionally excluded from public search-engine results.

### Inventory history and cashier workflow

Before the bulk inventory upgrade was applied, a full database dump was saved outside the web root at `%LOCALAPPDATA%\ClassicPOS\backups\inventory_db_before_bulk_pos_upgrade_20261015_013432.sql`. The migration is additive: it adds an active/archive flag and stock-before/after and duplicate-request tracking fields. It does not remove existing products, quantities, or history.

For another installation, back up its database before running the CLI-only migration. Set the connection environment variables for the same PHP CLI process, then run:

```powershell
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '3306'
$env:DB_NAME = 'inventory_db'
$env:DB_USER = 'root'
$env:DB_PASSWORD = ''
& 'C:\xampp\php\php.exe' 'C:\xampp\htdocs\AI-DRIVEN POS-main\database\migrations\20261015_bulk_inventory.php'
```

Use your actual database port and credentials; the migration makes no changes when its schema updates are already present. It is CLI-only and cannot be run through a browser.

Create a fresh backup before planned database changes. For XAMPP, use its bundled `mysqldump.exe` and choose a unique file name:

```powershell
$backupDir = Join-Path $env:LOCALAPPDATA 'ClassicPOS\backups'
New-Item -ItemType Directory -Force -Path $backupDir | Out-Null
$backupFile = Join-Path $backupDir ('inventory_db_' + (Get-Date -Format 'yyyyMMdd_HHmmss') + '.sql')
& 'C:\xampp\mysql\bin\mysqldump.exe' -h 127.0.0.1 -P 3306 -u root --result-file=$backupFile inventory_db
```

If MySQL requires a password, add `-p` and enter it at the prompt; do not put credentials in this file or a shared command log. To test a restore, create a separate empty database such as `inventory_db_restore_test` and import the backup there. Never import a dump into the active database unless you intentionally intend to replace its contents. Keep backups outside `htdocs`, restrict Windows account access, and periodically test restoring a copy.

From Command Prompt, a test restore can be done without touching the live database:

```cmd
"C:\xampp\mysql\bin\mysql.exe" -h 127.0.0.1 -P 3306 -u root -p -e "CREATE DATABASE inventory_db_restore_test;"
"C:\xampp\mysql\bin\mysql.exe" -h 127.0.0.1 -P 3306 -u root -p inventory_db_restore_test < "C:\Users\<your-windows-user>\AppData\Local\ClassicPOS\backups\<backup-file>.sql"
```

Use the same password prompt for each command if your MySQL account requires one. Delete the restore-test database only after confirming that it is the disposable test copy.

Stock additions, removals, corrections, sales, and reservations are recorded in Stock History. Existing historical products are archived rather than permanently removed. Administrators and managers can manage stock; cashier accounts can create sales, see only their own invoices, and cannot apply discounts or change invoice payment status. Use **Switch User / Cashier Login** to end the administrator session before signing in as a cashier. The cashier must log out before the next employee signs in.

On Products, select multiple active product rows with the checkboxes (or the header checkbox), then choose **Delete Selected**. Products with transaction or stock history are archived so their records remain available; products without history are permanently deleted. On Categories, select multiple rows and choose **Delete Selected**; products in deleted categories are kept and become uncategorized. Both bulk actions require administrator access and confirmation.

On **Products**, administrators and managers can add or edit a product's name, category, supplier, barcode, cost and selling prices, opening stock, reorder level, and image. Category and supplier are optional; administrators can create and manage them from **Categories & Suppliers**. Product images can be previewed before saving, replaced, or removed. Opening stock may be zero; later stock changes should use **Add/Adjust Stock** so they are recorded in inventory history. Barcode values must be unique.

If a product is missing from the normal list or sale screen, change the Products status filter to **Archived Products** or **All Products**. An administrator can restore an archived product with its restore button. In this installation, all 64 existing products are currently archived; they were not changed by the product-form update. Restore only the products you intend to sell.

To remove only unwanted inventory history records, open **Inventory** and choose **Manage & Delete History** (or use **Stock History** in the sidebar). As an administrator, tick the checkbox beside each row to remove and choose **Delete selected history**. The header checkbox selects or clears all rows currently displayed. This removes only the selected history rows; it does not change stock quantities or delete invoices. The action is protected by a CSRF token and recorded in the user activity log. Managers can view and filter history, but only administrators can delete it.

The history screen also has **Delete all matching logs**. This separate option deletes all rows matching the current movement/date filters (not just the latest 500 shown). Clear the filters to target all inventory history and type `DELETE ALL` to confirm. Review filters and selected rows carefully before confirming. Stock request tokens are kept separately, so deleting a history row does not allow an old repeated stock request to change stock again.

Before enabling history deletion on another installation, back up its database and run the CLI-only `database/migrations/20261015_inventory_log_retention.php` migration with that installation's database connection settings. For example, after setting those environment variables in PowerShell:

```powershell
& 'C:\xampp\php\php.exe' 'C:\xampp\htdocs\AI-DRIVEN POS-main\database\migrations\20261015_inventory_log_retention.php'
```

The migration safely preserves any request tokens already present. This installation's backup, made before the migration, is at `%LOCALAPPDATA%\ClassicPOS\backups\inventory_db_before_log_cleanup_20261015_111916.sql`.

### AI Business Adviser

Administrators and managers can open **Business Adviser** from the sidebar. It uses the OpenAI **Responses API** and enables its `web_search` tool for questions about current Zimbabwean market information, suppliers, prices, regulations, and trends. The adviser dashboard also shows POS-derived sales, inventory, recorded gross-profit estimates, and low-stock indicators. Web citations are clickable; check the original source and publication date when available.

The Business Adviser requires `OPENAI_API_KEY` in the environment inherited by PHP/Apache. It defaults to `gpt-4o-mini`; set `OPENAI_MODEL` to use another Responses API model, and optionally set `OPENAI_MAX_OUTPUT_TOKENS` (300–2500; default 1400) to control answer size. API use may incur charges. The PHP cURL extension must be enabled. Never put the key in project files, browser JavaScript, or chat messages. Set it as a Windows environment variable and restart PHP/Apache; for a PHP development server, start a new process after configuring the variable. See [OpenAI data controls](https://developers.openai.com/api/docs/guides/your-data), [Responses web search](https://developers.openai.com/api/docs/guides/tools-web-search), and [current API pricing](https://developers.openai.com/api/docs/pricing).

#### Install adviser profile storage

The adviser adds one new profile table; it does not replace or rewrite products, sales, inventory, invoices, or other POS records. Back up the database first, then run the CLI-only migration using the same database settings as the application:

```powershell
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '3306'
$env:DB_NAME = 'inventory_db'
$env:DB_USER = 'root'
$env:DB_PASSWORD = ''
& 'C:\xampp\php\php.exe' 'C:\xampp\htdocs\AI-DRIVEN POS-main\database\migrations\20261016_business_adviser_profile.php'
```

Change the port and credentials to match your MySQL installation. This is an additive, repeatable migration; it creates the optional profile table only.
The backup created before this installation's migration is `%LOCALAPPDATA%\ClassicPOS\backups\inventory_db_before_business_adviser_20261019_161846.sql`.

#### Configure and test

1. In Windows, open **Edit environment variables for your account**, add a user variable named `OPENAI_API_KEY` with your API key as its value, then restart VS Code and the PHP server. If Apache runs as a Windows service, configure the variable for the account/service environment that starts Apache and restart it. Do not paste the key into this README or any PHP/JavaScript file.
2. Sign in as an administrator or manager and open `http://localhost:8082/business_adviser.php`.
3. Check that the dashboard loads, optionally save a business profile, and refresh the page to confirm the profile remains saved.
4. With the API key configured, ask **How are my sales and estimated gross profit trending?** to test POS analysis. Then ask about a current Zimbabwe supplier, market trend, or regulation; the answer should include clickable sources if the API returns citations.
5. Without a key, the metrics/profile should still load and the page should explain that AI answers and live search are not configured. No live AI request can be tested until a valid key is configured.

The current application is configured for **MySQL**, not SQLite. Its database is a single shared POS database with no business/tenant ID separating one company's records from another. The adviser is therefore restricted to administrator and manager roles and treats this installation as one business; this is not multi-tenant isolation. Its optional profile is shared by users of this POS.

The database currently has no expenses ledger, transaction-level currency, cash-flow records, or paid-amount history for partial invoices. The dashboard therefore labels revenue separately from estimated gross profit and does not claim net profit, cash flow, or exact receivables. Gross-profit estimates use current product costs, which may not equal historical purchase costs, and exclude operating costs. The chosen currency is only a display label for existing POS figures because the currency is not saved with each transaction.

For AI requests, the adviser sends the question, the saved optional business profile, and aggregate POS figures to OpenAI. It does not send customer contact details, credentials, or individual transaction rows. For web-search questions it omits product-level stock and seller lists from the AI request. The model is advisory only: it cannot change POS records or place orders. If `OPENAI_API_KEY` is not configured, the dashboard metrics and profile still work, but AI answers and live web research are unavailable.

The older Inventory Assistant remains available. Live research from that existing chatbot still uses its existing Brave Search configuration (`BRAVE_SEARCH_API_KEY`) and existing research flow; it is separate from the new Business Adviser.

### Facebook Marketplace listings

Administrators and managers can open **Facebook Marketplace** from the Products page or sidebar. The page prepares a title, description, POS price, and product photo for items whose recorded stock is above zero, then opens the Facebook Marketplace listing form. Copy the prepared details, download and upload the photo, choose Marketplace's category and location, and review and publish the listing while signed into Facebook.

Marketplace listing creation is finalized by the seller on Facebook; the POS does not automatically publish a Marketplace listing, create paid ads, or require Facebook Page API credentials. Marketplace features and eligibility depend on the Facebook account and region. No database migration or API token is needed.

Archived products with recorded stock are included because they may still be physically available, but are clearly marked. You must confirm that an archived product is genuinely available before opening Marketplace for it. The price currency is not stored per product in this POS, so confirm and enter the correct currency label. A local POS address is never added to the listing; customers cannot use it as a public shop link.

## What's Inside

- products with profit tracking and category management
- invoices (in/out stock) with receipt printing
- QR codes (scan with camera or upload)
- AI forecasting and chatbot (natural language)
- reports and analytics
- real-time notifications (low stock alerts, system events)
- stock reservations with chatbot integration
- role-based access control (admin / manager / cashier / viewer)
- Facebook Marketplace listing preparation for in-stock products (seller reviews and publishes on Facebook)
- user management with activity logging
- account settings (profile + password)
- CSRF protection and rate limiting
- mobile responsive UI
- monochrome design (white/grey/black)

## Features

**Invoice System** — create invoices, auto stock deduction, print layout (receipt + full invoice), payment tracking, customer management

**QR Codes** — generate codes, scan with camera, quick stock updates, bulk printing

**Profit Tracking** — cost vs selling price, auto calculations, color-coded indicators, margin analysis

**AI Stuff** — stock forecasting, trend analysis, and a natural-language assistant. Local sales analytics use this installation's `sale_items` records; customer-pattern reporting uses anonymous counts from `sales`.

**Reservations** — reserve stock via chatbot or UI, track active/completed/cancelled, auto stock deduction and return, CSV export

**Notifications** — real-time low stock alerts, system events, priority levels (low / medium / high / critical), role-targeted delivery, mark as read, auto-refresh every 30s

**Role-Based Access Control (RBAC)** — four roles with different permissions. The sidebar and pages adapt based on role. Categories and user management are admin-only; inventory, product changes, and stock history are admin/manager-only; cashiers can create sales and view their own invoices.

**User Management** — admin-only. create/edit/suspend users, assign roles, reset passwords, view activity log, sticky notes panel

**Account Settings** — any logged-in user can update their profile (name, email) and change their password

**Security** — CSRF tokens on all forms, rate limiting on sensitive actions, input validation, activity logging, account lockout on failed logins

**UI** — button hierarchy, icon-only table actions, loading states, animations, tooltips, mobile responsive tables, accessibility (WCAG 2.1)

## User Roles

| Role | Access |
|------|--------|
| `admin` | everything — users, categories, inventory, reports, settings |
| `manager` | inventory, products, reports (no user management or categories) |
| `cashier` | create sales and view own sales (no inventory adjustment, reports, discounts, or user management) |
| `viewer` | read-only — products and reports |

## Chatbot Commands

try these in the chatbot:
- `check stock laptop`
- `reserve 5 units of product 123`
- `show low stock products`
- `forecast`
- `help` (shows all commands)

---

## SCREENSHOT
- some parts of the system in action:

## Dashboard
![Dashboard](screenshot/readme_dashboard.png)

## Product Management
![Product Management](screenshot/readme_products.png)

## Inventory
![Inventory](screenshot/readme_inventory.png)

## Invoice System
![Invoice System](screenshot/readme_invoices.png)

## Reports & Analytics
![Reports & Analytics](screenshot/readme_reports.png)
![AI Forecast](screenshot/readme_aiforecast.png)

## Adminpage
![Admin Page](screenshot/readme_adminpage.png)

---

## Requirements

- PHP 7.4+
- MySQL/MariaDB
- Apache (or whatever)
- XAMPP if local
- modern browser

## Documentation

all the detailed stuff is in the `docs/` folder:

- `docs/README.md` — full feature list and setup guide
- `docs/CHANGELOG.md` — what changed and when

## Recent Updates (October 19, 2026)

- **RBAC hardening** — strict role gating on categories, inventory, and user management pages
- **Sidebar now role-aware** — links hidden based on user role (no more seeing pages you can't access)
- **Chatbot business intelligence and research** — local analytics use the installed `products`, `sale_items`, `categories`, and (for anonymous customer aggregates only) `sales` tables; optional source-backed research is documented above
- **AI Business Adviser** — Responses API with conditional web search, clickable citations, POS aggregates, optional shared business profile, and clear financial-data limitations
- **Notifications system** — real-time low stock alerts, system events, priority levels, role-targeted delivery
- **User management** — create/edit/suspend users, role assignment, activity log, sticky notes panel
- **Reservations page** — track active/completed/cancelled stock holds, CSV export
- **Account settings** — profile editing and password change for all users
- **Security layer** — CSRF protection, rate limiter, input validation, account lockout
- **AI chatbot UI overhaul** — improved chat interface with better UX

## Previous Updates (October 25, 2026)

- complete UI overhaul with button hierarchy
- icon-only table actions (horizontal layout)
- loading states, animations, tooltips
- mobile responsive tables
- accessibility features (WCAG 2.1)

---

## File Structure

```
AI-POWERED-INVENTORY/
├── config/
│   ├── database.php        - PDO connection
│   ├── database.example.php - config template (rename to use)
│   ├── session.php         - auth, RBAC helpers, activity logging, notifications
│   ├── error_handler.php   - input validation and error handling
│   ├── rate_limiter.php    - brute force / abuse protection
│   └── file_handler.php    - upload handling
├── includes/
│   ├── navbar.php          - top navigation
│   ├── sidebar.php         - role-aware sidebar
│   ├── chatbot.php         - chatbot widget
│   └── head.php            - shared HTML head
├── ai/
│   ├── chatbot_engine.php  - NLP command processor
│   ├── forecasting.php     - stock forecasting logic
│   ├── business_adviser.php - secured adviser JSON endpoint
│   └── business_adviser_data.php - POS metrics and shared profile access
├── api/
│   ├── notifications.php   - notification read/mark/check endpoints
│   ├── search_products.php
│   ├── get_product.php
│   ├── get_product_by_barcode.php
│   ├── get_customers.php
│   ├── quick_stock_update.php
│   └── csrf_token.php
├── css/js/                 - styles and scripts
├── database/
│   ├── inventory_db.sql    - main DB schema + seed data
│   ├── invoices.sql        - invoice tables (run if missing)
│   ├── add_qr_columns.sql  - QR column migration
│   └── migrations/         - repeatable CLI-only schema migrations
├── logs/                   - error logs
├── uploads/                - product images
│
├── dashboard.php           - main dashboard
├── business_adviser.php    - Zimbabwe SME adviser dashboard
├── facebook_marketing.php  - prepare an in-stock product listing for Facebook Marketplace
├── products.php            - product management
├── categories.php          - category management (admin only)
├── inventory.php           - inventory log (admin/manager only)
├── invoices.php            - invoice list
├── create_invoice.php      - invoice builder
├── view_invoice.php        - invoice viewer
├── print_invoice.php       - print layout
├── print_receipt.php       - receipt print layout
├── reservations.php        - stock reservations
├── qr_codes.php            - QR code generator/scanner
├── forecast.php            - AI forecast page
├── reports.php             - reports and analytics
├── notifications.php       - notification center
├── user_management.php     - user CRUD (admin only)
├── settings.php            - account settings
├── product_detail.php      - single product view
├── login.php               - login page
└── logout.php              - session destroy
```

## Troubleshooting

**invoice tables missing?** — run `database/invoices.sql` or just create an invoice (auto-creates)

**QR codes not working?** — enable camera permissions or use file upload

**profit calculations wrong?** — check `cost_price` column has values in your products

**user management broken?** — check that your `users` table has `email`, `first_name`, `last_name`, `status`, `created_by` columns. the page will tell you if columns are missing

**CSRF errors?** — session probably expired. just refresh and try again

**general issues?** — check browser console, verify database connection in `config/database.php`

## Code Notes

code isn't perfect — started as basic CRUD and kept adding stuff. works fine though. some debug `error_log()` calls still in user_management.php, feel free to clean those up.

## What I Learned

- PHP is actually useful
- invoicing easier than expected
- QR codes easier than expected
- RBAC is surprisingly not that hard once you have a session helper
- CSRF tokens everywhere > CSRF tokens nowhere
- UI refinement > redesign
- button hierarchy matters
- real-time notifications feel way more professional than they are to implement
- documentation helps (even casual)

## License

MIT or whatever. use it however you want.

---

built with PHP, MySQL, and too much coffee ☕
