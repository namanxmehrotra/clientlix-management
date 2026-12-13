# Performance review (Phase 8, #1595)

Measured on 13 December 2026 with a test install of 400 clients, 300 orders, 300 invoices and 119 tickets
(PHP 8.3, MariaDB, Apache on one machine). Each figure is the median of three warm requests; queries were
counted with the MariaDB general log.

## What changed

- **Sign-in checks once per request.** Every `isAdminLoggedIn()` / `isClientLoggedIn()` loaded the staff or
  client row again; an admin page asked up to ten times and a client page up to 18 (`Clientlix\Authorization`).
- **"Is this extension active?" once per request.** A client page asked the database 17 times; a change to an
  extension forgets the answer (`Extension\Service::isExtensionActive()`, `Doctrine\SiteStamp`).
- **Ticket list in a few queries.** The page's clients, their groups and their names load in one query each
  instead of one per ticket; staff names once per staff member (`Support\Service::listToApiArray()`,
  `Client\Groups::prime()`).
- **Saved-card gateways once per request.** A client's page looked up the same payment gateway up to 14 times
  (`Invoice\SavedCards`).

## Staff pages

| Page | Before | After |
|---|---|---|
| Dashboard | 87 ms, 186 queries | 79 ms, 169 queries |
| Clients | 53 ms, 85 queries | 46 ms, 63 queries |
| Orders | 46 ms, 61 queries | 36 ms, 41 queries |
| Invoices | 40 ms, 50 queries | 32 ms, 32 queries |
| Support tickets | 66 ms, 187 queries | 52 ms, 73 queries |
| A client | 140 ms, 281 queries | 103 ms, 223 queries |
| An order | 99 ms, 194 queries | 72 ms, 110 queries |
| An invoice | 71 ms, 137 queries | 56 ms, 78 queries |
| Activity | 41 ms, 71 queries | 29 ms, 30 queries |
| Extensions | 34 ms, 62 queries | 30 ms, 32 queries |
| Settings | 33 ms, 46 queries | 29 ms, 30 queries |
| Products | 42 ms, 62 queries | 40 ms, 46 queries |

## Client pages

| Page | Before | After |
|---|---|---|
| Home (signed in) | 54 ms, 110 queries | 42 ms, 84 queries |
| Orders | 50 ms, 94 queries | 42 ms, 70 queries |
| Invoices | 49 ms, 106 queries | 43 ms, 82 queries |
| Tickets | 49 ms, 97 queries | 39 ms, 73 queries |
| Services | 43 ms, 90 queries | 38 ms, 66 queries |

## Still worth a look

- A client's page (223 queries) and the dashboard (169) are many small, different queries (one per widget,
  invoice line or order), not a repeat; each would need its own batching.
- The ticket list still loads each client's Doctrine entity once (25 small primary-key queries a page).
