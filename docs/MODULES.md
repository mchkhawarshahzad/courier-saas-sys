# Modules and workflows

Each module lists its responsibility, the phase that delivers it, and what it depends on.

| Module | Responsibility | Phase | Depends on |
|---|---|---|---|
| Core | Audit log, money, settings, UI support | 1 | – |
| Tenancy | Tenant context, scoping, hosts, files, queues | 1 | Core |
| Identity | Users, roles, permissions, sign-in, invitations | 1 | Tenancy |
| Billing | Plans, limits, subscriptions; add-ons, credits, invoices | 1, 9 | Tenancy |
| Platform | Super admin panel, tenant lifecycle, support access, announcements | 1, 9 | Billing, Identity |
| Onboarding | Sign-up, provisioning, first-run setup | 1, 9 | Platform |
| Branches | Offices, hubs, franchises, staff scope, coverage | 2, 8 | Identity |
| Merchants | Business accounts, stores, warehouses, address book | 2, 3 | Branches |
| Shipments | Booking, pieces, labels, imports, status workflow | 2 | Branches, Merchants |
| Tracking | Events, timeline, public tracking | 2 | Shipments |
| Reports | Queries, exports, queued generation | 2 → 8 | all |
| Website | Tenant site, CMS, domains, quote, public booking, customer accounts | 3 | Shipments, Pricing |
| Portal | Merchant portal: team, address book, bulk booking, requests | 3 | Merchants, Shipments, Reports |
| Riders | Riders, vehicles, shifts, assignments | 4 | Branches |
| Dispatch | Pickups, delivery runs, attempts, routes | 4, 8 | Riders, Shipments |
| Manifests | Bags, manifests, trips, reconciliation | 4 | Shipments, Branches |
| Returns | RTO, reverse pickup, partial return | 4 | Dispatch |
| Pricing | Basic weight-slab rates and charge breakdown (2); zones, rate cards (5) | 2, 5 | Shipments |
| COD | Collection, handover, settlement, payout | 5 | Riders, Accounting |
| Accounting | Ledger, invoices, payments, wallets | 5 | Merchants |
| Rider app | Flutter client and its sync API | 6 | Riders, COD |
| Notifications | Templates, channels, delivery log | 1 (platform email), 7 | all |
| Integrations | Public API, webhooks, shops, carriers | 7, 8 | Shipments |
| International | Customs, HS codes, incoterms, FX | 8 | Pricing |
| Support | Tickets, complaints, claims | 8 | Shipments |

## Workflows

### Company sign-up to working tenant

```mermaid
stateDiagram-v2
  [*] --> pending: sign-up form
  pending --> active: approve (or auto-approve)
  pending --> rejected: reject with reason
  active --> suspended: suspend with reason
  suspended --> active: reactivate
  active --> terminated: terminate
  suspended --> terminated: terminate
  rejected --> [*]
  terminated --> [*]
```

1. Sign-up creates the tenant, its subdomain, its default roles and the owner account without a password.
2. Approval starts the subscription (trial or paid) and emails the owner a single-use link to set a password. The link proves the email address.
3. The owner completes setup: company profile, branding, regional settings, team.
4. Termination blocks access and keeps data until the retention period ends. Purging is a separate, audited operation.

### Subscription

```mermaid
stateDiagram-v2
  [*] --> trialing
  [*] --> active
  trialing --> active: activate
  trialing --> grace: trial ends
  active --> grace: period ends unpaid
  grace --> active: renew
  grace --> expired: grace ends
  expired --> active: renew
  active --> cancelled: cancel at period end
  trialing --> cancelled: cancel
  cancelled --> active: renew
```

Grace keeps full access and shows a notice. Expired and cancelled subscriptions lock the staff panel to the subscription page. Data is never deleted by expiry.

### Shipment status (Phase 2, configurable per tenant)

| From | Allowed next |
|---|---|
| Booking created | Pickup requested, Received at origin, On hold, Cancelled |
| Pickup requested | Pickup assigned, Received at origin, Cancelled |
| Pickup assigned | Picked up, Pickup requested, Cancelled |
| Picked up | Received at origin, Lost, Damaged |
| Received at origin | Sorting, Out for delivery (same branch), On hold, Return initiated |
| Sorting | Bagged, Dispatched from origin, On hold, Damaged, Lost |
| Bagged | Dispatched from origin, Sorting |
| Dispatched from origin | In transit, Received at destination hub, Received at destination branch, Lost |
| In transit | Received at destination hub, Received at destination branch, Lost, Damaged |
| Received at destination hub | Sorting, In transit, Received at destination branch, On hold, Damaged |
| Received at destination branch | Out for delivery, On hold, Return initiated, Damaged, Lost |
| Out for delivery | Delivered, Delivery attempted, Delivery failed, Lost, Damaged |
| Delivery attempted | Out for delivery, On hold, Delivery failed, Received at destination branch |
| Delivery failed | Out for delivery, On hold, Return initiated |
| On hold | the status before the hold, Return initiated, Cancelled |
| Return initiated | Returning to sender, On hold |
| Returning to sender | Returned to sender, Lost, Damaged |
| Damaged | Return initiated, Returned to sender, Delivered |
| Delivered, Returned to sender, Cancelled, Lost | terminal; correction only by an authorised, audited reversal |

The transition runs under a row lock: check the operation id → check rule → check permission and branch → check required remarks or recipient → write event → update shipment. Notifications join in Phase 7 and live updates in Phase 4, both after commit.

Every status belongs to a fixed category (at a facility, in transit, delivered and so on). Companies change labels, add statuses and edit the allowed steps; reports and counters use the category, so they keep working.

### Booking and import (Phase 2)

The panel form, the branch counter and the CSV or Excel import build the same input and call `ShipmentBooker`. The counter also records arrival at the origin branch. An import has two steps: rows are read and checked in the queue, then the user confirms and the valid rows are booked in chunks. Each row remembers its shipment, so a retried chunk skips what is already booked.

### Which branches a person sees (Phase 2)

`all_branches.view` opens every branch. Without it a person sees the branches they are assigned to, plus those below them when assigned to a region. No assignment means no shipments. A shipment is visible to its origin, destination and current branch.

### Website and portal (Phase 3)

One host serves four areas. `/` is the courier's public website, `/account` its customers, `/merchant` its merchants, `/app` its staff. The last three share the `web` guard and one session, and each checks the account type on every request.

- **Pages.** Every page is a row with a `kind`. Kinds such as `rates` or `branches` put a working tool on the page; the words around it belong to the tenant. Sections come from `SectionCatalogue`, which defines the fields of each type; the builder, the validation and the templates all read it.
- **Languages.** The default language has plain addresses, others start with their code: `/ur/services`. A page without a translation shows the default language and says so to search engines. Interface words come from `lang/`, content from the tenant.
- **Safe HTML.** Rich text and custom HTML pass through one allow-list when saved and again when shown. The content security policy blocks inline scripts as a second barrier.
- **Links.** Sections store a page reference or an address. Only `https`, `http`, `mailto`, `tel` and local paths are accepted.

```mermaid
stateDiagram-v2
  [*] --> claimed: add domain
  claimed --> verified: TXT record found
  claimed --> [*]: remove
  verified --> primary: make main address
  primary --> verified: another becomes main
  verified --> claimed: another tenant proves control, and our record is gone
```

### Who may book (Phase 3)

`ShipmentBooker` receives a `Booker`: staff, a merchant's user, a customer or a visitor. The booker decides which branches, merchants and prices are allowed; the rest of the path is the same for all. For everyone but staff the origin branch is found, not chosen: the merchant's home branch, else the branch that collects in the sender's city, else the branch named in the website settings. Without one, booking is refused with the company's phone number.

### Merchant account (Phase 3)

Registration creates a pending merchant and sends an email link; choosing a password confirms the address. A pending merchant can complete the profile and upload documents. Booking opens when staff approve. Only decided merchants count toward the plan, so sign-ups by strangers cannot use up its places.

### Merchant requests (Phase 3)

A merchant cannot change a status. It asks, and staff accept or decline. Accepting a pickup moves the booked shipments to "Pickup requested"; accepting a cancellation or return makes the same status change a member of staff would make, under the same rules.

### Custody (Phase 4)

A status says how far a shipment is. Custody says who has each piece now: the **sender**, a **person** (rider or staff), a **branch**, a **manifest** on the road, the **receiver**, or nobody because it is **lost**. "Transit" is used when a company moves parcels without manifests.

- Every change adds a row to `custody_events` with the holder before and after, the person, the time and, when known, the position. Rows are never changed.
- Scans move custody piece by piece. The status of the shipment follows its last piece: it leaves when no piece is left at the branch, and arrives when every piece that is not lost has arrived.
- A status changed by hand moves custody too, so the history has no gaps whichever way staff work.
- While a parcel is on a run, in a bag or on a manifest, its status cannot be changed by hand. The message names the run, bag or manifest.

Actions such as "dispatch this manifest" check their own permission once. The status steps they cause still follow the company's workflow. When a step is missing in between (for example "Sorting" before "Bagged"), it is recorded as well.

### Riders and runs (Phase 4)

A rider is an account of type `rider` with its own area at `/rider`: a light set of pages for a phone browser, for days without the app. Riders have no staff rights. What they may do comes from the work assigned to them.

```mermaid
stateDiagram-v2
  [*] --> assigned: dispatcher assigns
  assigned --> loaded: every piece scanned
  assigned --> dropped: taken off the run
  loaded --> done: delivered or collected
  loaded --> failed: reason recorded
  loaded --> dropped: brought back without a visit
  assigned --> done: pickup collected
  assigned --> failed: pickup not possible
```

A **run** is one rider's work for one day. Starting it moves the loaded parcels to "Out for delivery". It closes when every stop has a result and the rider holds nothing from it any more.

| Result at the door | Shipment status | Then |
|---|---|---|
| Delivered | Delivered | custody to the receiver, proof stored |
| Part delivered | Delivered, for the pieces taken | the rest becomes its own shipment `…-R1`, which returns |
| Nobody there, closed, wrong address, other day wanted | Delivery attempted; after the company's maximum, Delivery failed | back to the branch, new try or return |
| Refused | Delivery failed | back to the branch, decision by staff |
| Damaged | Damaged | back to the branch, decision by staff |

**Proof of delivery** holds the name, relation, signature, photo, code check, position, note, time, rider and the amount collected. The company decides which of signature, photo, code and position are required. The code has six digits, is stored as a keyed hash, allows five tries and lasts a day. It goes to the receiver by email; without an email address, staff create it and read it out by phone. SMS follows in Phase 7. Amounts are recorded here; the cash ledger is Phase 5.

**Automatic assignment** proposes, a person confirms. Priority parcels come first, then early delivery windows, then the oldest. A rider qualifies when active, allowed to deliver, on duty or planned for that day, at the same branch, in the right zone, and with room for the weight and number of pieces. Among those the one with the fewest stops wins. A parcel without a rider shows the reason.

### Hub and linehaul (Phase 4)

Scan into bag → seal → add bags and loose parcels to a manifest → give it a trip with vehicle and driver → dispatch → scan at the destination → reconcile.

A manifest lists pieces; a bag puts all its pieces on the list, and scanning an intact bag receives them together. With a broken seal every piece is scanned. Each line ends with one result:

| Result | How it is settled |
|---|---|
| Received | nothing to do |
| Missing | found (scanned later), never sent (back to the sending branch), or lost |
| Extra | kept here and sent on from here |
| Damaged | continues its journey, or is stopped with the status "Damaged" |

A manifest closes when no line is open. Return parcels travel on return manifests, never mixed with forward ones. A trip has two or more stops; leaving a stop dispatches the manifests that start there.

### Returns (Phase 4)

| Kind | What happens |
|---|---|
| Return to origin | an undelivered parcel goes back to the sender, for a reason: refused, wrong address, nobody there, damaged, asked for |
| Partial | some pieces were delivered, or the merchant wants some back; the others become a shipment of their own |
| Reverse pickup | after delivery, a new linked shipment collects from the receiver and brings it to the sender |
| Exchange | a new parcel goes out and the old one is collected at the same door, on the same run |

Returns need authorisation, which can carry a charge. The parcel then travels on return manifests to its origin branch and is handed to the merchant at the counter or by a rider, with a name and signature. The merchant confirms in the portal or reports a problem. Return stock lists what waits at each branch.

### Live updates (Phase 4)

After commit, a change is announced on the private channel `tenants.{ulid}.operations` through Laravel Reverb. The message only says what kind of thing changed; the page then asks the server for data, so all permission checks apply. Without a WebSocket server the page asks every 20 seconds. The map shows where each rider last scanned or finished a stop. The app sends the way of the whole shift (Phase 6).

### Ledger (Phase 5)

Every amount is posted in double entry by one class, `Ledger`. An entry has a source (for example "collection 81") and a purpose, unique together, so the same event posts once. Lines carry an account, a currency, the amount and its value in the company's base currency, and for some accounts a party: rider, branch, merchant, supplier or bank account.

- **Balances** per account, party and currency are kept beside the lines and changed in the same transaction. The audit report recomputes them.
- **Never changed.** The models refuse updates and deletes. Each entry holds a hash over its content and the entry before, so a change made around the application is found. A mistake is corrected by a reversal, which mirrors the entry, or by an adjusting entry.
- **Currencies.** An amount that enters a balance is valued at the day's rate; one that leaves takes the average value of the balance with it. The difference is posted as exchange gain or loss.
- **Closed periods.** Nothing can be dated on or before the closing date.
- **Order of locks.** Postings of one company follow each other: the ledger row is locked last, at the end of a transaction, and for a short time.

| Account | Party | Meaning |
|---|---|---|
| Branch cash, Cash awaiting count, Cash on the way | branch | money in the till, handed in but not counted, sent to head office |
| Bank | bank account | |
| Rider cash, Rider differences | rider | cash held, shortage not yet decided |
| Uninvoiced charges, Receivables | merchant | delivered service before and after the invoice |
| COD payable | merchant or sender | collected for them |
| Settlements payable | merchant | approved, not yet paid out |
| Merchant credit | merchant | paid in advance: the prepaid wallet and payments not yet matched |
| Reserved for shipments | merchant | taken from the wallet by a booking |
| Suppliers | supplier | unpaid bills |
| Rider pay | rider | commission earned, not yet paid |
| Tax payable, Shipping income, Other income, Expenses … | – | |

### COD (Phase 5)

| Step of the brief | What happens | Ledger |
|---|---|---|
| 1. Merchant books | the amount is expected and shown as "to be collected", but it is not money yet | – |
| 2–3. Rider delivers and collects | `cash_collections` row with holder "rider" | Dr Rider cash · Cr COD payable (· Cr Shipping income and tax, when the receiver pays) |
| 4. Hands over to the branch | `cash_transfers` lists the collections | Dr Cash awaiting count · Cr Rider cash |
| 5. Branch counts | counted amount is entered; a difference opens a case | Dr Branch cash ± Rider differences · Cr Cash awaiting count |
| 6. Branch sends to head office or bank | transfer with reference | Dr Cash on the way · Cr Branch cash |
| 7. Finance reconciles | amount received is confirmed; the collections in it become "reconciled" | Dr Bank or Branch cash ± Cash differences · Cr Cash on the way |
| 8–9. Settlement | collections, minus charges, returns, open invoices and adjustments; approved by a second person | Dr COD payable · Cr Receivables, Cr Settlements payable |
| 10. Payout | one or several payments with a unique bank reference | Dr Settlements payable · Cr Bank |
| 11. Completed | when paid in full | – |

A delivery at the counter starts at step 5: the branch has the cash. One collection per shipment and purpose is enforced by a unique key, not only by code. A collection can be in one settlement that is not void. The company chooses whether a collection can be settled once counted or once received by finance. Only collections that a transfer covers in full travel with it and become "reconciled", the oldest first. A walk-in sender without an account is paid from the till, against a signature name.

```mermaid
stateDiagram-v2
  [*] --> prepared
  prepared --> void: discard
  prepared --> approved: another person approves
  approved --> part_paid: first payout
  approved --> completed: paid in full
  part_paid --> completed: rest paid
  approved --> void: before any payout, entries reversed
```

Reopening a delivered shipment reverses its collection while the rider still holds the cash or the branch has it uncounted in no transfer. Later it is refused and names the transfer or settlement; an adjustment corrects the amount instead.

### Charges, invoices and payments (Phase 5)

| Who pays | When the charge is posted |
|---|---|
| Merchant account | when the parcel is first accepted: Dr Uninvoiced charges · Cr Shipping income, Tax payable |
| Prepaid merchant | booking reserves the amount (Dr Merchant credit · Cr Reserved), cancelling returns it; the charge itself as above |
| Sender in cash | when accepted: Dr Branch or Rider cash · Cr Shipping income, Tax payable |
| Receiver | with the delivery. When the parcel comes back instead: merchant's account, or the sender pays when collecting it |

An invoice lists charges not invoiced before and moves them from "Uninvoiced charges" to "Receivables". Weekly or monthly invoices are made by the scheduler, one per merchant, currency and period. A settlement that deducts charges makes their invoice too and pays it from the COD ("compensation"), so each charge is on exactly one invoice. Credit notes lower an invoice, debit notes raise it; an issued document is never edited. A payment first becomes merchant credit and is then allocated to invoices.

The credit limit covers receivables, uninvoiced charges and shipments booked but not accepted yet, minus credit. A merchant's row is locked while a booking checks it.

### Pricing (Phase 5)

A **price list** is the default of the company or the contract of a merchant, in one currency. It has **versions**: draft and published. A published version is never edited; a copy becomes the next draft. The version valid on the day of booking applies.

A version holds rules, slabs and surcharges. The most specific rule for a service wins: city before zone before country before anywhere, first for the receiver's side, then the sender's.

1. Chargeable weight: the higher of actual and volumetric weight, rounded up to the version's step.
2. Freight: slab by weight, plus steps above the last slab, plus distance beyond the free kilometres, plus extra pieces; at least the rule's minimum.
3. Surcharges in their order: fuel, remote area, own ones (percent of freight, per kg or fixed, with minimum and maximum).
4. COD fee and insurance.
5. Promotion or discount.
6. Taxes valid on the day, on the taxable lines.
7. Every line is rounded to the currency's smallest unit before adding. When the shipment is in another currency than the price list, lines are converted at the day's rate.

Distance is the straight line between the sending and receiving branch, or to the receiver's position when known. Real road distance needs a routing service (Phase 8).

The lines, the version, and the exchange rate are stored with the shipment and never recalculated. Before publishing, a draft can be tried in the calculator and against recent shipments, which shows the old and new total of each.

### Rider app and offline sync (Phase 6)

The rider enters the address of the company, or scans the code on the page of the rider, and signs in once. The phone then holds a token that stands for this device. Staff see the devices of a rider and can sign them out.

The phone keeps two things in its database: the last picture of the work that the server sent, and a queue of actions. What the rider sees is the picture with the queue applied on top, so every step shows at once, with or without a connection.

```mermaid
sequenceDiagram
  participant R as Rider
  participant P as Phone
  participant S as Server
  R->>P: Save delivery
  P->>P: store action (UUID, time, files)
  P->>S: files, one by one
  P->>S: batch of actions, in order
  S->>S: known UUID? return the first result
  S->>S: otherwise do it, or refuse it
  S-->>P: result of each action
  P->>S: ask for the work again
  S-->>P: new picture
```

| Case | What happens |
|---|---|
| Online | The action is sent at once. A mistake, such as a wrong amount, is shown on the form and nothing is stored |
| No connection | The action stays in the queue and is sent when the connection returns |
| Answer lost on the way | The phone sends the action again; the server returns the first result |
| Work changed meanwhile | For example, the branch gave the stop to someone else. The action is refused and listed under Riders, App messages, with files, time and the cash the rider reported |

Staff either try a refused action again, after putting right what stood in the way, or mark it as settled with a note. The rider sees the answer in the app.

Times: a phone sends its own clock with each batch. The server works out the difference, so a wrong clock does no harm. An action never lies in the future or before its parcel was loaded. Ledger entries carry the day they are posted.

A delivery code can only be checked by the server. Without a connection it is stored and checked later; a wrong one is refused into the list.

Handing in cash, new delivery codes and signing in need a connection. Location is sent in small batches during the shift, kept for 30 days, and shown to dispatchers as the way of a day.

Push messages go through Firebase, from the queue, and say only that something changed. The app then asks for the work.

### API (Phase 7)

`https://<company>/api/v1`, with `Authorization: Bearer <key>`. A key belongs to one merchant and is made in the portal by whoever holds `portal.api`, or by staff for the merchant. It has a name, scopes and perhaps an end date. Behind each key stands a service account of that merchant, so that the API goes through the same booking, requests and visibility rules as the portal, and history shows which key did something. Service accounts cannot sign in and do not appear in the team.

| Scope | Endpoints |
|---|---|
| `shipments.read` | list, show, track, labels, proof of delivery |
| `shipments.write` | book one, book up to 100, cancel |
| `requests.write` | pickup requests |
| `rates.read` | rate quotation, services, branches |
| `finance.read` | COD statement, settlements, invoices |
| `orders.write` | orders of the merchant's own website |
| `webhooks.manage` | webhook subscriptions |

- **Same request twice:** writes need an `Idempotency-Key`. The first request stores a row under a unique key before it works; a second one waits for its result and gets the same answer. Keys are kept for 24 hours.
- **Limits:** 120 requests a minute for each key, and the monthly number of the plan for the company. Both are in response headers.
- **Errors** have one shape: `code`, `message`, `errors`, `request_id`.
- **Log:** method, path without numbers, status, duration, key and request id, for 30 days. No bodies.
- **Versions:** the version is in the path. Within a version only additions are made.

### Events and notifications (Phase 7)

```mermaid
flowchart LR
  A[Status change, settlement, invoice, payment] -->|same transaction| B[(happenings)]
  B -->|after commit, queue| C{Who and how}
  C --> D[Messages: email, SMS, WhatsApp, push, in the app]
  C --> E[Webhooks]
  C --> F[Shops]
```

A happening is written in the same transaction as the change, so it is neither lost nor sent for something that was rolled back. A job then writes one row per message, unique for happening, channel and recipient, and one job sends each. A scheduled command picks up happenings whose job got lost.

| Event | Sender or merchant | Receiver |
|---|---|---|
| Booking confirmation, pickup confirmation | yes | – |
| Dispatched, in transit | yes, off at first | yes, off at first |
| Out for delivery | yes, off at first | yes |
| Delivery code | – | always, on every channel that is set up and for which the shipment has an address or number |
| Delivered, failed delivery | yes | yes |
| Return initiated | yes | – |
| COD settlement completed, invoice generated, payment received | yes | – |

- **Texts:** the company changes them per event, channel and language. Placeholders come from a fixed list per event. Without an own text the standard text of the language is used.
- **Which bookings:** single bookings of a merchant and of a customer are confirmed. Bulk bookings and returns are not, because the person has just seen the list.
- **Sent at least once:** if a worker is killed after a provider took the message and before that is written down, the message goes out twice. The other way round it would be lost.
- **Providers:** email through the company's own SMTP server, or the platform's; SMS through Twilio; WhatsApp through Meta's Cloud API, which needs templates approved by Meta; push to browsers by the Web Push standard, and to the rider app through Firebase. Credentials are encrypted, never shown again, and can be tried with a message to oneself.
- **Failures:** a temporary error is retried after 1, 5, 30 and 120 minutes. A final one, such as a wrong number, is not.
- **Preferences:** merchants and customers choose event and channel in their account. Receivers without an account stop email with a link in the message, and SMS by replying STOP at Twilio.

### Webhooks (Phase 7)

`POST` with JSON. `X-Courier-Signature: t=<time>,v1=<HMAC-SHA256 of "time.body">`. Any 2xx answer within 10 seconds counts as received. Otherwise it is sent again after 1, 5 and 30 minutes, 2, 6, 12 and 24 hours. After 3 days without any success the endpoint is switched off and the merchant told. The order is not guaranteed; each event has an id and a time, and the same id may come twice. The events are those of the notifications, one kind for every status change, and `ping` for a trial. Staff see a merchant's keys and webhooks on the merchant's page and can revoke a key. Only HTTPS, only public addresses, no redirects; the address that was checked is the one connected to.

### Shops (Phase 7)

| Shop | Orders come by | Results go back by |
|---|---|---|
| WooCommerce | signed webhook and import through its REST API | order note, status and meta data |
| Shopify | signed webhook, and import through its GraphQL Admin API | fulfilment with tracking number, order marked as paid |
| Magento / Adobe Commerce | import through its REST API every 5 minutes | shipment with track, order comment |
| OpenCart | our extension, signed | the same extension |
| Custom PHP website | our PHP client | webhooks |
| Anything else | `POST /api/v1/orders` | webhooks |

An order becomes one row, unique for shop and order number, before anything is booked. The merchant chooses whether orders are booked at once or wait for a click, which states of an order count, where parcels are collected, and which service is used. An order that cannot be booked keeps its reason in the list. Every call to a shop is in the log of the integration for 30 days, without credentials or content. The content of an order is deleted after 90 days; what remains is its number, so that it is not booked again.

- **What fails** is tried again after 1, 5 and 30 minutes, 2, 6 and 12 hours. After that it stays in the list, and the merchant can start it again.
- **What the merchant corrects** in an order stays, also when the shop sends the order again.
- **Cancelled in the shop** after booking: a cancellation request goes to the company, which decides.
- **Magento** has no webhooks of its own, so new orders arrive within five minutes. For the other shops the same question every five minutes finds webhooks that got lost.
- **OpenCart** has no suitable API for orders, so we supply an extension, which the merchant downloads from the portal.

### Carriers (Phase 7, used in Phase 8)

`CarrierAdapter` describes what a carrier can do: rates, booking, label, tracking, cancellation, pickup. Each carrier is one class that names its credentials and abilities. A company sets up accounts under Carriers, and only an account whose credentials the carrier has accepted can be used. Phase 7 contains the framework and one adapter for partners that run this same platform, tested between two companies. Phase 8 adds DHL Express, FedEx, UPS and Aramex.

| | Prices | Booking and label | Tracking | Cancellation | Pickup | Collects cash |
|---|---|---|---|---|---|---|
| DHL Express | yes | yes | yes | not offered by its API | yes | no |
| FedEx | yes | yes | yes | yes | yes | no |
| UPS | yes | yes | yes | yes | yes | no |
| Aramex | yes | yes | yes | not offered by its API | yes | yes |

- **State of these four:** written after the official descriptions, and never yet tried with a real account. The form says so. The constant `UNTRIED` is removed from a carrier once its test system has booked, labelled, tracked and cancelled a parcel.
- **Test or live:** each account says which system its key belongs to.
- **Cash at the door** is refused for carriers that do not collect it, before anything is booked.
- **An outage while booking** leaves the handover open, because the parcel may be booked. None of the four promises that a repeated request books once, so a person looks at the carrier's site and says what is there. A failed sign-in comes before the booking and is a clear no.
- **Labels** are given only once by DHL, FedEx and UPS, so they are stored at booking. FedEx and UPS send pictures, which become one PDF with a page per piece.
- **Tracking of several pieces:** for FedEx and UPS a shipment is delivered only when all pieces are. A delivery after the way back has begun counts as returned.
- **Aramex** gives its list of tracking codes only to customers, and the public ones contradict each other. So its plain words are used, such as "Delivered" or "Out for delivery". All other words are shown and move nothing.

### Franchises and partners (Phase 8)

A **partner** is any company we share money with: a franchise that runs branches of ours, or a delivery partner that carries parcels for us. Both have agreements, rules, commissions and statements, so there is one set of tables and one calculation.

```mermaid
flowchart LR
  A[Parcel accepted] --> B{Agreement in force?}
  C[Delivered] --> B
  B -->|yes| D[Commission entry] --> E[Ledger: commission expense to partner payable]
  F[Shipment corrected] --> G[Reversal of the entry]
  D --> H[Statement: prepared] -->|another person| I[Approved]
  I --> J[Paid by bank]
  I --> K[Kept from branch cash]
```

| Event | Earned by | When | Counted on |
|---|---|---|---|
| Booking | the franchise of the sending branch | the parcel is accepted | a fixed amount, or a percentage of the freight without tax |
| Delivery | the franchise of the delivering branch, or the partner that carried it | delivered | the same |
| Revenue share | the franchise of the sending branch | delivered | a percentage of the charges without tax |

- **Which rule:** of the agreement in force on that day, the rule for the service, otherwise the rule for all services. One rule per event.
- **Same shipment, both ends in one franchise:** booking and delivery are both earned.
- **Franchise cash:** the till of a franchise branch is the ordinary till. A statement shows what the till holds beside what is owed, and the company may let the franchise keep its commission from it.
- **Owner:** holds the role Franchise owner, sees only the branches of the franchise, and cannot change rules or approve statements.

### International shipping (Phase 8)

A shipment is international when the countries of sender and receiver differ. Its declaration belongs to it from booking on and can be completed until it leaves.

| Question | Decided by |
|---|---|
| May these goods go there? | restriction rules: country or all, HS prefix or word, refuse or need a document |
| Is the declaration complete? | goods with HS code of 6 to 10 digits, origin, quantity, weight and value; Incoterm; reason for export |
| What will it cost at the border? | duty rates by country and HS prefix, tax rate and free allowance, typed in by the company. An estimate |
| Who pays it? | Incoterm: DDP the sender, otherwise the receiver |

The check runs in the status machine, so no screen, scan, app or import can let a parcel leave without it.

### Handing over to a carrier (Phase 8)

```mermaid
stateDiagram-v2
  [*] --> booking: intent saved
  booking --> booked: carrier answered
  booking --> failed: carrier refused
  booking --> unsure: no answer
  unsure --> booked: asked again with the same key, or checked by a person
  booked --> cancelled
  booked --> done: delivered or returned
```

The intent is saved before the carrier is called, with one open handover per shipment. If the answer is lost, the state says so instead of guessing. Tracking is asked for on a schedule, and each event is stored once. Carrier words are translated to our statuses by a table per carrier; a word that is not in it is kept and shown but moves nothing.

A carrier's invoice is a file. Each line is matched by number and gets one result: as agreed, dearer, cheaper, unknown or charged before. Accepting posts a supplier bill for the accepted lines only.

### Support and claims (Phase 8)

Tickets come from the portal, the customer account, the contact form or staff. States: open, waiting for the customer, solved, closed. An answer of the customer opens a solved ticket again; a closed one is followed by a new one.

A claim belongs to a ticket and a shipment: loss, damage or delay. It goes from submitted to approved or declined, and from approved to paid. The amount is limited by the declared value and the liability of the company. Payment is a credit to the merchant's account or a payout, posted once.

### Routes and arrival times (Phase 8)

Order: nearest next stop, improved by exchanging and moving stops until nothing gets shorter, with lateness weighed far above distance. Up to 200 stops, in the request. Up to seven doors, every order is tried; beyond that the search stops after 1.5 seconds. Stops at the same door count as one. The distance table comes from the straight line with a factor for roads, or from an OSRM server that the company names. Arrival times are written to the stops and counted again after each result.

### SLA (Phase 8)

A policy names service and route, the hours allowed, and what does not count: time on hold, closed days. A shipment keeps the promise it was booked with. Breaches are recorded once by a scheduled check and by delivery itself; the report compares the end with the due time and does not use the alerts, so a missed alert cannot improve it.

### Platform billing (Phase 9)

One invoice carries everything a company pays the platform for. Each line says what it is for, and **paying the invoice is what makes it happen**: extend the subscription, start or renew an add-on, add credits. No other path does.

```mermaid
flowchart LR
  R[Renewal due] --> I[Invoice: open]
  O[Order by the company] --> I
  U[Use of last month] --> I
  C[Change of plan] --> I
  I -->|card, bank transfer or credit| P[Paid]
  P --> E[Each line takes effect]
  I -->|replaced or withdrawn| V[Void]
  P --> F[Refund, over chosen lines]
```

| Question | Rule |
|---|---|
| When is a renewal invoiced? | some days before the end (7 by default), for the subscription and all add-ons that end in that time. It is due on the last day |
| What if it is not paid? | grace, then the end, as before. The invoice stays open; paying it later starts a new period on that day |
| Once only | every renewal and every month of use has a key that is unique over all invoice lines |
| Upgrade now | the unused part of the old price is taken off, the same part of the new price is added, by the second. If less than nothing remains, it becomes credit |
| Another interval | the unused part is taken off and a full new period starts today |
| Downgrade by the company itself | at the end of the period, without credit |
| Trial | a change costs nothing. Paying early keeps the rest of the trial |
| Credit | a journal per company that only grows. It is used first for the next invoice. It is not cash and not counted as such |
| Tax | by country of the company, unless it is exempt. Counted per line and rounded per line, so lines always add up |
| Discounts | one per line, the best. A fixed amount is spread over the lines it is for |
| Refund | back to the card or by hand, over chosen lines. It does not take back what the line did; the platform decides about that separately |

**Payments.** Bank transfers are recorded by an admin with a reference. Cards go through Stripe: the company pays on Stripe's page, and may keep the card there for later invoices. We store the last four digits and Stripe's own identifier, never a card number. Before each charge the attempt is saved with a key, so a lost answer is asked for again and not charged again. Webhook and return page both report the same payment; the reference is unique, so the second one changes nothing.

### Add-ons (Phase 9)

| Kind | What it does |
|---|---|
| Feature | switches a feature on, or adds to a limit, times the quantity |
| Carrier connector | opens one carrier. While such an add-on is for sale, the carrier needs it |
| Shipment credits | adds shipments that are used after those of the plan, oldest expiry first |
| Pay per use | beyond the limit, booking (or the API) goes on and every unit has a price, billed monthly |
| Service | something people do, such as training. Nothing switches on |

Prices: once, monthly, annually, per use, each per currency. Source: purchased, given for free by an admin with a reason, or part of a plan. An add-on of a plan has no row of its own: like limits it follows the plan at once.

**Order of use for shipments:** the plan of this month, then credits, then paying per shipment. The counter of the month is locked first, so parallel bookings wait for each other. Pay per use stops while an invoice of the company is overdue.

**Costs.** An add-on can have provider costs: per use, per month or per sale. They are written down per month from what was really used, also for free and bundled add-ons, because the provider wants its money either way. Other costs are typed in and corrected by a counter entry.

### Privacy and retention (Phase 9)

Each company sets how long it keeps logs, messages, positions, proofs, closed tickets and personal data of finished shipments, within limits the platform sets. Every night the rest is removed. Erasing a person replaces names, addresses, telephone numbers and email with neutral values on finished shipments, and leaves amounts, dates and places. Open shipments and unpaid money stop an erasure, and the page says so.

A closed company keeps its data for the days the platform sets. After that an admin can delete it: every row and file with its key, except the platform's own invoices and payments. The platform's own reports keep amounts and dates without the name.

Erasure leaves a mark, so an erased shipment is not shown as if its data were missing by mistake. Copies in backups live on until they expire; [DEPLOYMENT.md](DEPLOYMENT.md) says for how long.

### Two-factor sign-in (Phase 9)

Codes of an authenticator app, for admins, staff, merchants and customers. Riders do not have it: they sign in on a phone of their own, and work with gloves on; staff can sign a phone out. After the password the person is not signed in yet: the session only remembers who is asked. A code counts once; ten recovery codes count once each and are stored as hashes. A reset link changes the password and then asks for the code as well. The platform can require it for its admins, and each company for its staff: whoever has not set it up sees nothing else until it is done.

### Running the platform (Phase 9)

`app/Modules/Operations` looks after the software itself, not after parcels.

| Part | How |
|---|---|
| Backup | `mysqldump` in one transaction, compressed, encrypted in pieces with authentication, then sent to the backup disk with a description beside it: checksum, and what the ledger and other tables add up to. Files are copied once, because a stored file never changes |
| Restore | Only into an empty database. The checksum is compared before the first statement runs. The description beside the copy is enough; the lost database is not needed |
| Trial | Every week into a database of its own: totals, books of every company, every file. Then it is dropped |
| Faults | One row per kind of fault, by class and place in our code. Messages are stored without quoted text, numbers, addresses and long words; queries without values |
| Speed | Each page adds to counters in Redis after the answer went out; every five minutes they move to one row per page and hour. The 95th percentile is read from eight steps, so it is "at most", not exact |
| Email | The same subject is not repeated for some hours. A fault that was marked as solved and returns is told again |
| Release | A folder per version and one link. The link moves back if `/health` does not answer well |
