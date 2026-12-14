# Clientlix roadmap

Clientlix is Medialix Communications LLP's billing and client management platform. It builds on FOSSBilling 0.8.8.

Work happens in phases. Each phase ends with passing tests, a commit, and the files written into the project folder. The next phase starts only after sign-off.

Issue numbers (#NNN) refer to the FOSSBilling issue tracker, which is where most of these requests came from.

| Phase | Theme | Status |
|---|---|---|
| 1 | Clientlix brand, third-party integrations and paid-plan gates removed | Done |
| 2 | GST invoicing (West Bengal) | Done |
| 3 | Help docs at clientlix.medialix.in | Done |
| 4 | Signed updates and release tools (1.1.0) | Done |
| 5 | Folder restructure: `public/` is the only web root | Done |
| 6 | Security: install defaults, sign-in alerts, session protection, audit log | Done |
| 7 | Store and visibility: savings, name your price, menu links, cart, SEO | Done |
| 8 | Privacy, backups, custom fields, tickets, error codes, translations, speed | Done |
| 9 | Admin and client redesign: warm neutral greys, charcoal dark mode, one design system | Done, awaiting sign-off |
| 10 | India first: Razorpay, UPI QR, TDS, GSTIN lookup, SMS and WhatsApp, DPDP and CERT-In; stronger staff sign-in | Built, awaiting sign-off (translations pending) |

---

## Done

### Phase 1: Clientlix brand
- Renamed everywhere: code namespace `Clientlix\`, UI, emails, docs, and the update channel.
- Removed the bundled third-party integrations and every paid-plan gate.

### Phase 2: GST invoicing
- GSTIN on company and client, place of supply, CGST+SGST inside West Bengal and IGST outside it.
- HSN/SAC per product, plus tax invoice wording and numbering.

### Phase 3: Help docs
- Help site at clientlix.medialix.in, linked from the admin panel.

### Phase 4: Signed updates
- Update packages are signed; the updater refuses an unsigned or altered package.
- Release tools, `config.php` written with mode 600, version 1.1.0.

### Phase 5: Folder layout
- `public/` is the only web root. `app/`, `config/`, `storage/`, `translations/`, `bin/` and `vendor/` sit beside it, out of reach of the web.
- Cron: `php bin/cron.php`. Document root: `clientlix-management/public`.

### Phase 6: Security
- Install defaults:
  - a random admin path (`/staff-xxxxxxxx`)
  - sign-in security on from the start
- New sign-in emails to staff and clients. Each email has a "This was not me" button that locks the account.
- Session protection:
  - staff idle timeout of 30 minutes
  - optional idle timeout for clients
  - a session ends when it moves to another network
  - "Sign out everyone" button
- Security audit log:
  - an HMAC chain, so tampering shows up
  - a verify button and CSV export
  - 365-day retention, adjustable

---

## Phase 7: Store and visibility (done)

### 7.1 Savings badge on longer billing cycles (#1037)
Already there: the store's cycle switch shows "Save up to X%".

Added in this phase:
- One server-side calculation of the saving, so every page shows the same number. The saving compares a cycle's price with the monthly price times the number of months. Free and one-time prices never show a saving.
- The product's order page shows "Save X%" next to each billing cycle.
- An admin setting, on by default: *Orders → Settings → Show savings on longer billing cycles*.

Done when the order page and the store show the same percentage for the same product, and turning the setting off hides both.

### 7.2 Name your price (#1419)
- A per-product option, "Let the client choose the price", with a minimum amount and an optional suggested amount.
- The client types the amount on the order page. The cart refuses anything below the minimum, in the cart's currency.
- The chosen amount carries into the order, the invoice, and every renewal. Promo codes apply to it as normal.

Done when an order placed at, say, ₹1,500 against a ₹1,000 minimum invoices ₹1,500 and renews at ₹1,500, and an amount below the minimum is refused.

### 7.3 Custom menu links (#396)
- A new *Menu Links* section on the *Custom Pages* admin page. Each link has:
  - a label
  - an address: a page of this site (`/page/about`) or an external `https://` link
  - a place: the side menu or the top bar
  - who sees it: everyone, guests only, or signed-in clients only
  - whether it opens in a new tab
  - a position
- When a page has no side menu (for example, for visitors who are signed out), the side menu links show in the top bar instead.
- External links get `rel="noopener noreferrer"`. Only `http(s)` addresses and site paths are accepted, so a `javascript:` link can't be saved.
- These links work alongside custom pages that are already shown in the menu.

Done when a link added in the admin appears in the chosen place for the chosen audience, and an unsafe address is refused.

### 7.4 Cart (#556)
Already there: cart changes from guests require the session token, POST, and the same origin, so they are CSRF-safe. The cart also follows the client's currency after sign-in.

Added in this phase:
- Guest carts that have sat unused for 30 days are removed by cron, so the cart table doesn't grow forever. The number of days is set in *Orders → Settings*, and 0 keeps carts forever.
- Cart suggestions:
  - Each product can list suggested products.
  - The cart page shows up to 4 suggestions for what is in the cart, leaving out what is already there and anything hidden or unavailable.

Done when old carts disappear after the cron run and the cart page shows suggestions with a working "Add" button.

### 7.5 SEO (#64)
Already there:
- IndexNow sitemap submit on cron, with a manual "Submit now" button
- Google and Bing verification codes
- the meta description and robots fields

Added in this phase:
- Each search engine has its own row: IndexNow hub, Bing, Yandex, Seznam and Naver. Each row shows that engine's last submit and result, and has its own "Ping" button.
  - Each row has a tick box for whether cron submits to that engine. By default only the IndexNow hub is ticked, because it passes the submit on to the other engines.
  - Google stopped accepting sitemap pings in 2023. The page says so and points to Search Console instead.
- An on/off switch for automatic submits, on by default.
- The installer asks "Tell search engines when pages change?" (default yes).
- Public pages carry a canonical link, Open Graph and Twitter card tags, and JSON-LD:
  - on every page, an Organization record built from the company name, logo and site address
  - on product pages, a Product record with its offers

Done when every engine has its own status line, turning the switch off stops cron submits, and a public page passes a structured-data check.

---

## Phase 8: Privacy, backups and operations (done)

### Privacy (#254)
- Clients can download all their data as one ZIP containing JSON and their invoice PDFs.
- Clients choose what they share: marketing email and profile fields.
- IP address logging can be switched off.
- Accounts inactive for a set time can be purged after a warning email.
- ~~More columns are encrypted at rest: phone numbers and addresses.~~ Dropped: about 30 parts of the code read these fields directly (search, invoices, mass mail), and GST invoices keep their own copy of the buyer's address, so encrypting the client record would add risk for little protection.

### Backups (#1704)
- Restore from the admin panel.
- S3-compatible storage (AWS, Backblaze, Wasabi, R2, MinIO).
- Automatic backup before each update, with one-click rollback.

### Custom fields and mass mail (#1386)
- New custom field types: yes/no, date, and a dropdown.
- Mass mail filters: marketing opt-in, and a yes/no custom field set to true or false.

### Tickets (#1697)
- A new "Answered" status, set when staff reply.
- Auto-close after a set number of hours with no client reply (default 72), with an email.

### Error codes (#195)
- Codes 0xxx are core, 2xxx are server and 3xxx are domain errors.
- Each error shows its code and a short link to `clientlix.medialix.in/e/NNNN`.

### Live update progress (#65)
- The update screen shows each step as it runs: download, verify, backup, migrate, finish.

### Translations (#1681, #1680)
- Module names, activity entries and backend errors become translatable.
- Twig placeholders replace string joins, so every language can use its own grammar.
- The missing strings get translated.

### Performance (#1595)
- Query and cache audit of the slowest admin and client pages, with before and after timings.
- Done: see [docs/PERFORMANCE.md](docs/PERFORMANCE.md). The ticket list went from 187 to 73 queries, an order from 194 to 110.

---

## Phase 9: Redesign (done, awaiting sign-off)
- One design system for the admin panel and the client area: warm neutral greys, a charcoal dark mode and a
  matching warm light mode, neutral buttons (charcoal on light, near-white on dark) and blue links. Same buttons, cards, tables, forms, badges, tabs, alerts,
  menus and dialogs in both. Flat surfaces: the glow, glass and gradient effects are gone. See
  [docs/DESIGN.md](docs/DESIGN.md).
- Light and dark modes. New visitors and staff see the mode of their device; the light/dark button still overrides it.
- Right to left (Arabic, Persian, Hebrew): the shared rules use logical properties only.
- WCAG 2.1 AA: every text colour pair 4.5:1, control edges 3:1, in both modes. A test checks the palette.
- The default brand colour is charcoal (#1f1e1d). A brand colour chosen in the admin still recolours both areas.
- Also: new installs number invoices CLX instead of CF, and the error page and installer use the palette.

## Phase 10: India first and stronger sign-in (built, awaiting sign-off)
Payments and invoices:
- Razorpay gateway (#63): UPI, cards, net banking and wallets on Razorpay Payment Links, and automatic renewals with
  UPI Autopay, a card or an e-mandate (Razorpay Subscriptions). Signed returns and webhooks; payments are read back
  before they count; refunds.
- UPI QR on unpaid rupee invoices, on the page and the PDF (#64), from your UPI ID: no gateway fees. Staff mark the
  invoice paid with the UTR.
- TDS (#65): "Record TDS" on an invoice (section, rate, PAN, Form 16A), credited and applied so the client pays the
  rest; a TDS Register report.
- GSTIN (#65): the format and check character were already checked; a "Check GSTIN" button now looks it up in the GST
  registry (through Cashfree's paid Verification API) and fills in the legal name and state.
- Rupee amounts in the Indian format: ₹1,00,000 (#66).
- SMS and WhatsApp through MSG91: sign-in codes, invoice reminders and payment receipts. Needs DLT registration.

Compliance (#66):
- DPDP Act 2023: a consent record at each sign-up, a grievance officer on the client's Privacy tab, and the existing
  data download and deletion request.
- CERT-In: the audit log and activity logs are kept 180 days at least.

Security:
- Staff must use an authenticator app or passkey when turned on (#67); no email PIN alone.
- Risky actions ask for the code again (#68): gateway keys, API keys, deleting clients, refunds, staff changes,
  backups restore and more, for 10 minutes.
- Breached passwords are refused (#69), checked with Have I Been Pwned's k-anonymity range API.
- Signed-in devices for clients and staff (existing Sign-ins tab), and API keys limited to IP addresses with an expiry
  date (#70).

Pending: translations of the new texts into the 43 languages, and the new languages Tamil, Telugu, Marathi, Gujarati,
Malayalam and Punjabi.

