# Mobile Shop ERP

A git_gadget software project by [K. M. Nadim Shahariar](https://github.com/nadim-shahariar), Founder of git_gadget and Co-Founder of Widget Innovation.

[Engineering case study](https://github.com/nadim-shahariar/nadim-shahariar/blob/main/case-studies/mobile-retail-erp.md) · [LinkedIn](https://www.linkedin.com/in/k-m-nadim-shahariar-37b21a190/) · [Portfolio](https://kmnadimshahariar.widgetinnovation.com/)

A production-oriented Laravel application for a single or multi-branch mobile handset shop, built against `MASTER_PROJECT_SPECIFICATION.md`.

**Current build: Phase 0 + Phase 1 + Phase 2 core complete, with partial Phase 3–6.** That includes POS, customers/shops, invoices, dues and installment schedules, reminders, exchange/trade-in, temporary shop delivery, repair desk, purchase lots, supplier payments, quick stock entry, quick expenses, salary/advance ledger, a profit sheet and a double-entry ledger. Cashier shifts, returns/refunds, approval thresholds and the full report/export suite are **not implemented**; the UI does not pretend they are. See [IMPLEMENTATION_STATUS.md](IMPLEMENTATION_STATUS.md).

---

## What works today

- **POS terminal** — table-style sale screen with IMEI handset rows, accessory rows, split cash/bank/card/bKash/Nagad tenders, invoice discount, customer quick-add and printable invoice. Modelled on the vehicle-parts POS, adapted for serialized handsets.
- **Customers & shops** — credit limits, outstanding balances, due collection with oldest-overdue-installment allocation and a separate receipt/journal.
- **Installments & reminders** — `DUE` or monthly `INSTALLMENT` schedules at sale posting, anchored month-end dates, partial payments, overdue reminders and a collection link that targets the exact invoice/branch.
- **Exchange / trade-in** — incoming phone or accessory, condition snapshot, split customer/counter payouts, old IMEI restocking and atomic rollback.
- **Temporary delivery** — send a handset to a shop/person with deposit liability, return/refund it, or confirm its sale and apply the deposit.
- **Expenses & salary** — POS quick expenses with staff/supplier/other recipients, salary months, advances and from-salary payments posted through the ledger.
- **Double-entry accounting** — chart of accounts, per-unit payment accounts, balanced journals for sales, purchases, opening intake and adjustments, unique source keys, ledger-to-stock reconciliation.
- **IMEI lifetime identity** — one physical handset, one persistent identity, full append-only event history, cost-basis cycles, duplicate protection across both IMEI slots.
- **Excel-like inventory grid** — server-side search/filter/sort/pagination, inline condition edits, IMEI correction, cost columns masked by permission, unit scoping.
- **Purchases** — draft entry with per-device IMEIs, accessory quantity lines, computed totals, atomic receipt into stock, immutable after receipt.
- **Accessories** — per-unit balances, weighted-average cost, movement ledger, reservations, reorder points.
- **Unit transfers** — request → dispatch (in transit, not sellable) → receive, with reservations and a full audit trail.
- **Unified stock entry** — choose **Phone** for IMEI fields or **Product** for name/SKU/buying price/stock (optional selling price). Existing accessory SKUs are restocked; new ones create the catalog product.
- **Shop sheet row entry** — model/IMEI/buying party/storage/battery/cycles/colour/box/buy & sell price/receiving date/due reason/adapter & cable bundle, exactly as the existing Excel row. See [docs/SHEET_ROW_MAPPING.md](docs/SHEET_ROW_MAPPING.md).
- **Bulk paste & Excel/CSV import wizard** — validation, duplicate detection, dry run, per-row error report, batch audit.
- **IMEI history screen** — cycles, events, actors, documents, current custody/sellability.
- **Safe delete** — delete mistaken manual phone entries (single or selected) with automatic opening-journal reversal, and delete unused catalog products; sold/purchased/used records are protected.
- **POS stock counter** — the POS header shows how many available phones are in the active unit.
- **Reports workspace** — sidebar Reports page with day/month/year grouping, today/week/month/year/custom ranges, sales/purchases/dues/expenses/collections/supplier payments/stock valuation and a print button.
- **Accessory removal** — Accessories stock has a Delete action that writes off remaining stock and archives the item while retaining purchase/sale history.
- **Invoice correction** — an owner/manager can correct a posted invoice's prices, discounts, reference buying price, customer and note; the invoice number is kept, stock/payments stay untouched and the accounting difference is posted with an audit trail.
- **Invoice delete/void** — eligible posted invoices can be deleted/voided from the sales list or invoice screen; phone cycles and accessory stock return, journals/tenders reverse, and the VOIDED record remains for audit.
- **POS line price editor** — every sale line has Edit for sale price and a display-only reference buying price; the reference price never creates a purchase or supplier payable.
- **Safer tendering** — due sales ask for confirmation, a customer is required, selecting a payment method fills an empty tender with the remainder, and split rows prefill the unallocated balance.
- **Roles, units, staff, settings, audit log** — owner/manager/cashier/staff with server-side permissions and unit scope.
- **Bilingual shell** — English + Bangla navigation/common labels; full translation is a later phase.

Deliberately absent: cashier shifts, returns/refunds/credit notes, approval thresholds, full report pages/exports, 80 mm thermal printing, and automatic carry-forward of excess salary advances. The A4 invoice and configurable invoice branding are implemented.

---

## Requirements

- PHP **8.2+** with `bcmath`, `mbstring`, `intl`, `gd`, `zip`, `pdo` (sqlite and/or mysql), `fileinfo`, `openssl`
- Composer 2
- Node.js 20+ and npm (for asset build)
- SQLite (default) or MySQL 8+/MariaDB 10.6+
- No Redis required

---

## First installation after Git clone / pull

Use one installation folder and one separate database per rented shop. `gi_gadget` is the software identity; the renter’s shop name, currency and logo are editable in **Settings → Shop / renter identity**.

```bash
# From the project folder, after cloning/pulling the source:
composer run setup
php artisan serve
```

`composer run setup` installs PHP dependencies, prepares `.env` and `APP_KEY` only when missing, prints a one-time **Installation key**, installs frontend dependencies and builds assets. It does not seed demo products or a default-password owner.

Open **http://127.0.0.1:8000/install** (or your hosted domain). First visits to the app redirect here until installation is complete:

1. Check requirements and enter the Installation key printed in the terminal. To see the same key again, run `php artisan gi:prepare`.
2. Choose MySQL, MariaDB or SQLite. For MySQL/MariaDB, first create an **empty database** and a database user in your hosting panel; enter database name, user, password, host and port. SQLite needs only a simple database name and creates its own local file. Existing databases containing tables are rejected at the connection step.
3. Enter the renter’s shop name, address, phone, optional logo, currency code/symbol, timezone and first unit name.
4. Enter the first admin’s name, email and password. No shared default credentials are created.
5. Review and install. Tables, permissions, accounts and the first unit/admin are created; then sign in with the chosen email/password.

Use **Settings** to change renter branding or add units later, and **Staff and access** to add salary-only staff or login accounts with custom permissions. Each rented shop’s data is isolated by its database; this is a separate-installation model, not multiple tenants sharing one login/database.

### Hosted installation

Point the domain’s document root at this project’s **public/** directory, enable HTTPS and run the commands as the application’s deployment user. PHP must be able to read/write `.env`, `storage/`, `database/` for SQLite, and `bootstrap/cache/`. The setup key and installation lock are private files under `storage/app/private/gi-installation/`; do not publish that folder. Uploads are limited to PNG/JPG/WebP logos (2 MB).

The installer works without a database-backed session or cache and without the Vite development server. After setup, database credentials stay in `.env`, passwords are hashed, and the installer is locked. Keep the installation lock and `.env` when deploying updates. An existing legacy shop with user accounts is also treated as installed and cannot be claimed by the wizard.

### Updating an installed shop

```bash
git pull
composer install --no-dev --optimize-autoloader
npm ci
npm run build
php artisan migrate --force
php artisan config:cache
php artisan route:cache
```

Do **not** run fresh/reset migrations or seed a bootstrap owner during an update. Composer’s preparation step detects an existing shop and leaves its credentials and branding unchanged. Keep backups of the database, `.env` and uploaded logos before deployments.

---

## Daily work from POS

- **POS → Quick tools** opens customers, suppliers, salary, invoices, lot orders, models, import and stock in a popup. Close **Done · back to POS** to keep working on the current sale.
- **Staff salary → + Add staff** creates a salary-only staff member on that screen. Email and login can be added later from Staff & login access.
- **Inventory → Transfer** asks for the destination and an optional note, then confirms the move in place. It does not open a separate transfer page.
- **Lot orders:** create an order with model, quantity and per-phone price. Leave IMEI empty until arrival. Open **Receive phones**, choose the model being scanned and scan received IMEIs. Choose due/paid/partial payment and click **Add received phones to stock**. Phones not received stay pending; cancel them only if they will not arrive.
- Phone, purchase, lot and bulk entry support typing a new model/variant and saving with the entry. Catalog and Excel import also provide **Type / add phone model** without leaving the current screen.

## First-run walkthrough

1. Sign in as the owner. Open **Settings** and set the real business name, address, phone, timezone and currency symbol.
2. Open **Catalog** and create a phone product + at least one variant (storage/colour). Create suppliers in **Suppliers**.
3. Open **Staff & Access** and create manager/cashier/staff accounts with unit assignments.
4. Add stock either:
   - **Add phone** — one handset with IMEI, condition and cost; or
   - **Purchases → New purchase** — multiple phones + accessories, save draft then receive; or
   - **Excel Import** — map an XLSX/CSV, dry-run, commit.
5. Use **Inventory** to search by IMEI, filter by unit/state, and open **History** for the lifetime timeline.
6. Use **Unit Transfers** to move reserved stock: request, dispatch, then the destination user receives it.
7. The **POS** sells a handset (closes its cycle and appends the SOLD event), adds accessories, splits payment and prints the invoice. A due sale needs a customer; shop credit limits are enforced.
8. **Sales & invoices** lists posted invoices; **Customers** shows outstanding balances and collects dues.
9. **Payment reminders** show overdue installment/credit amounts; clicking Collect opens the customer with that invoice and branch preselected.
10. **Staff salary** sets/finalizes monthly salary, applies advances and posts salary payable/expense; **expenses** can be paid from salary or as normal operating expenses.
11. The **Control Center** now shows posted sales, collections, receivables and gross profit alongside inventory figures.

---

## Testing

```bash
php artisan test                 # SQLite test suite, including isolated installer databases
./vendor/bin/pint --test         # code style
```

Coverage includes money arithmetic, IMEI rules, atomic purchase receipt and rollback, duplicate IMEI protection, transfer round-trips with exact custody/sellability, double-receipt rejection, unit-scope leakage, cost masking, import validation/commit, dashboard metrics and access control.

**Not covered:** MySQL row-lock concurrency, browser UI tests, XLSX fixtures, queue/backup behaviour.

---

## Project documentation

- [IMPLEMENTATION_STATUS.md](IMPLEMENTATION_STATUS.md) — what is built, test evidence, gaps, next slice
- [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) — system architecture, invariants, state machine, folder structure, security
- [docs/SHEET_ROW_MAPPING.md](docs/SHEET_ROW_MAPPING.md) — the shop's Excel columns mapped to app fields, including what is intentionally deferred to POS
- [docs/ERD.md](docs/ERD.md) — implemented schema, ER diagram, indexes, migration order, planned tables
- [docs/PERMISSIONS.md](docs/PERMISSIONS.md) — auth design, permission catalogue, role matrix, policies
- [docs/PHASE_PLAN.md](docs/PHASE_PLAN.md) — phase-by-phase plan and acceptance gates
- [docs/source/MASTER_PROJECT_SPECIFICATION.md](docs/source/MASTER_PROJECT_SPECIFICATION.md) — original specification contract (copied into the repo)
- [docs/source/DEEPSEEK_BUILD_PROMPTS.md](docs/source/DEEPSEEK_BUILD_PROMPTS.md) — original implementation prompts

---

## Design decisions in one minute

- **Services own transactions.** Livewire components never write multi-table financial/inventory state directly.
- **Events, not mutations.** Custody/sellability changes are appended to `inventory_events`; posted records are never deleted.
- **Database-enforced invariants.** Unique normalized IMEI, one open cycle via unique guard, unique document numbers, restricted FKs.
- **Decimal money only.** `DECIMAL(18,2)` + bcmath `Money`; averages at 4 decimals.
- **Unit scope is server-side.** Derived from the pivot on every query; request parameters are never trusted.
- **No invented numbers.** Sales/P&L metrics are absent until journals exist; unknown battery/cycle values render as "Unknown", not zero.

---

## License

Proprietary — the shop owner's project. No open-source license granted.