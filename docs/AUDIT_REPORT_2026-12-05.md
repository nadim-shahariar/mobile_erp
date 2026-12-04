# gi_gadget Mobile Shop ERP — Software Check Report

**Tarikh:** 2026-12-05 · **Branch:** `main` (commit `1202a1e`) · **Stack:** Laravel 12, Livewire 3, PHP 8.4, SQLite

---

## 1. Shongkhepe (Summary)

| Check | Result |
|---|---|
| Automated tests (PHPUnit) | ✅ **288/288 pass** (1819 assertions, ~33s) |
| PHP syntax lint (app, routes, config, database) | ✅ Kono error nai |
| Code style (Pint) | ✅ Pass |
| Frontend build (Vite) | ✅ Build hoyeche |
| npm dependency audit | ✅ 0 vulnerability |
| Composer dependency audit | ⚠️ **7 ta security advisory** (Laravel + Symfony) |
| Manual code review | ⚠️ **3 ta bug confirm**, kichu choto risk |

Shob mile software ta **stable ebong bhalo bhabe banano** — transaction, row-lock, idempotency key, double-entry journal, branch (unit) access check shob jaygay ache. Kintu niche likha shomossha gulo thik kora dorkar.

---

## 2. Confirm kora Bug (test chalaiye proman kora)

### 🔴 Bug 1 — Invoice edit korle `subtotal` er mane bodle jay → Profit sheet e vul hishab
- **Kothay:** `app/Domain/Sales/SaleCorrectionService.php:88` vs `app/Domain/Sales/SaleService.php:201`
- **Ki hoy:** POS e sale korle `subtotal` = line discount **baad diye** (net). Kintu invoice edit korle `subtotal` = line discount **shoho** (gross) save hoy.
- **Proman:** ৳60,000 phone, ৳1,000 line discount, ৳500 invoice discount:
  - Sale er por: `subtotal = 59000.00`, `grand = 58500.00`
  - Shudhu note edit korar por: `subtotal = 60000.00`, `grand = 58500.00` ← subtotal bodle gelo
- **Prabhab:** `app/Livewire/Reports/ProductLedger.php:85` invoice discount ke line e bhag korte `subtotal` use kore. Edit kora invoice e (jekhane line discount + invoice discount duto-i ache) invoice discount puro bhag hoy na → **Profit sheet e revenue/profit beshi dekhay**.
- **Fix:** Correction service e `subtotal` = line total er jogfol (net) rakhun, jate POS er shathe mile. Ager edit kora invoice gulo ekta migration diye thik korte hobe.

### 🔴 Bug 2 — "Allow negative accessory stock" setting kaj kore na
- **Kothay:** Setting save hoy `app/Livewire/Settings/SettingsPage.php:165` e, kintu `app/` er kothao seta **pora hoy na**.
- **Proman:** Setting ON kore stock 0 thaka charger becha try korlam → `InsufficientStockException` diye block hoyeche.
- **Prabhab:** Owner mone korbe setting on ache, kintu POS e becha jabe na. Confusing.
- **Fix:** Hoy `SaleService` (line 214) ar `AccessoryStockService::issue()` e setting ta use korun, noile Settings page theke option ta shoriye din.

### 🟠 Bug 3 — Invoice edit e "buying price er niche" becha atkay na
- **Kothay:** POS e `SellingPriceGuard` cost er niche price block kore (`SaleService.php:265`), kintu `SaleCorrectionService` e ei check **nai**.
- **Prabhab:** Keu invoice edit kore price ৳0 ba cost er onek niche namiye dite pare — kono warning chara. (Audit log thake, kintu block hoy na.)
- **Fix:** Correction e o `SellingPriceGuard` chalan, ba owner-only permission rakhun.

---

## 3. Onyanno Risk / Durbolota (code pore paoa)

### 🟠 Security — Dependency update dorkar
`composer audit` 7 ta advisory dekhacche:

| Package | Shomossha | Severity |
|---|---|---|
| laravel/framework | Numeric validation e boro exponent diye server slow kora jay (DoS) | High |
| laravel/framework | Crafted JSON body diye DoS | High |
| symfony/http-kernel | Forwarded header diye asset URL bodlano | — |
| symfony/mailer (2 ta) | STARTTLS / require_tls MITM bypass | — |
| symfony/routing (2 ta) | Generated URL onno host e jete pare | — |

**Fix:** `composer update laravel/framework symfony/*` chaliye abar test chalan.

### 🟡 External delivery e customer shudhu naam diye match hoy
- **Kothay:** `app/Domain/Deliveries/ExternalDeliveryService.php` (`send()`, ~line 66)
- Phone number na dile **same naamer prothom customer** ke dhore ney. Duijon "Rahim" thakle due vul manusher account e jete pare.
- **Fix:** Phone na thakle notun customer banan ba list theke select korte bolun.

### 🟡 Invoice edit e customer bodlano jay collection thakleo
- `SaleCorrectionService` customer change er age check kore na je ager customer er collection (`payment_allocations`) ei invoice e ache kina. (Void korte gele kintu ei check ache.)
- Ager customer er deya taka notun customer er invoice e chole jabe.
- **Fix:** Allocation thakle customer change block korun.

### 🟡 Choto bishoy
- **Accessory cost rounding:** Average cost 4 decimal e rakha hoy, kintu becha'r shomoy 2 decimal e round kore COGS post hoy. Onek din pore accessory inventory account e kichu poisa drift hote pare.
- **Purchase receive e permission error:** `PurchaseService::receive()` er moddhe `authorize('catalog.manage')` fail korle user friendly message er bodole 403 page ashe.
- **Profit sheet e purchase discount/charges dhora hoy na:** Discount/charges alada account e jay (design onujayi), tai product-wise profit e ei taka ashe na. Jani rakhun.
- **EMI + deposit:** EMI charge hishab e delivery deposit baad deya hoy na (`SaleService.php:282`). Bastobe khub kom hoy.

### ℹ️ Production e deploy korar age
- `.env` e `APP_DEBUG=true` ache — local e thik ache, kintu **live server e obosshoi `false`** korben, noile error page e secret dekha jete pare.
- `.env` git e commit hoy na — eta thik ache ✅.

---

## 4. Ja bhalo paoa geche ✅
- Proti sale/purchase/transfer/collection `DB::transaction` + `lockForUpdate` diye — double sale ba race condition er risk kom.
- Idempotency key (unique index shoho) — double-click e duibar invoice hoy na.
- Journal shob shomoy balanced check kore; posted invoice delete na kore **void + reversal** kore.
- Branch (unit) access service layer e check hoy — Livewire property tamper kore onno branch er data change kora jay na (Payroll, Repair, Expense, Delivery, Transfer, Collection check korechi).
- Installer token `hash_equals` diye check, throttle ache.

---

## 5. Fix status (2026-12-05 e kora hoyeche)

| Shomossha | Obostha | Ki kora hoyeche |
|---|---|---|
| Laravel/Symfony security advisory | ✅ Fixed | `laravel/framework` 12.75.0, Symfony patch; `composer audit` ekhon clean |
| Bug 1 — edit e subtotal | ✅ Fixed | Correction e subtotal ekhon line discount baad diye; ager edit kora invoice thik korar jonno migration `2026_12_05_000021_normalise_corrected_sale_subtotals` |
| Bug 2 — negative accessory setting | ✅ Fixed | Setting ON thakle POS search/add/sale e 0 stock er accessory becha jay; stock negative theke abar receive korle notun cost-i average hoy |
| Bug 3 — edit e cost er niche dam | ✅ Fixed | Price/discount bodlale `SellingPriceGuard` chole; shudhu note/customer bodlale ager invoice atke na |
| Collection thakle customer change | ✅ Fixed | Block kore, age collection reverse korte bole |
| Delivery te namesake customer | ✅ Fixed | Phone chara same naamer 2+ customer thakle phone number chay; ekjon thakle ager motoi take ney |
| Accessory rounding, purchase 403, EMI+deposit | ⏸️ Kora hoy ni | Choto bishoy, alada kore decide korte hobe |
| `APP_DEBUG=false` | ⏸️ Deploy er shomoy | Live server er `.env` e korben |

Test: **294/294 pass** (6 ta notun regression test).

---

## 6. Kon order e thik korben (recommendation)
1. **Dependency update** (security, shohoj) — `composer update` + test.
2. **Bug 1** (profit hishab vul) — data ke prabhabito kore.
3. **Bug 2** (setting kaj kore na) — decide korun rakhben na shoriye diben.
4. **Bug 3** + customer change check — invoice edit ke nirapod kora.
5. Delivery customer matching.
6. Deploy er age `APP_DEBUG=false`.
