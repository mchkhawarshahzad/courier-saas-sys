# Roadmap and acceptance criteria

Phases are delivered in order. A phase is complete only when every criterion below is met **and** the definition of done holds. Nothing in the original brief is dropped: each item is assigned to a phase in [FEATURES.md](FEATURES.md).

## Definition of done (every feature)

Migration, service, screens, permission checks, validation, audit entry, automated tests including a cross-tenant test, light and dark mode, 360 px layout, and documentation. No control is shown that does nothing.

## Phase 1 — Foundation

Project architecture, tenant isolation, authentication, roles, platform admin, onboarding, base UI.

- [x] A tenant-owned model queried without a tenant context throws.
- [x] Reads, updates, deletes, route binding, jobs, cache, files and sessions of tenant A cannot reach tenant B.
- [x] MySQL rejects a cross-tenant reference written with raw SQL.
- [x] A company can sign up, be approved, set a password by email link, and finish setup without developer help.
- [x] Suspending, expiring or terminating a tenant blocks its staff on the next request.
- [x] Plans, prices and limits are edited in the panel; none are hardcoded.
- [x] Staff and storage limits are enforced on the server, including under concurrent requests.
- [x] Default roles exist per tenant; custom roles work; nobody can grant a permission they lack or remove the last owner.
- [x] Support access needs tenant approval, expires, can be revoked mid-session, and is logged.
- [x] Dashboard figures match database queries.
- [x] All screens work at 360, 768 and 1440 px, in light and dark mode.

## Phase 2 — Courier operations

Branches, merchants, shipment booking, tracking numbers, labels, lifecycle, public tracking, basic reports, basic rates.

- [x] Tracking number format is configurable per tenant; 100,000 generated numbers from parallel workers contain no duplicate.
- [x] Every allowed transition succeeds and every other pair is refused; a concurrent double update records one event.
- [x] Single- and multi-piece bookings from admin, counter and CSV give the same result for the same input.
- [x] A 50,000-row import runs in the queue, reports errors by row, and is safe to retry.
- [x] Labels and airway bills print with barcodes and QR codes that scan.
- [x] Branch staff see only their branch's data.
- [x] Public tracking shows only customer-visible events and no personal data, and is rate limited.
- [x] Dashboard counters match report totals for the same period.
- [x] Charges follow the configured rates to the smallest currency unit, and a later rate change does not alter booked shipments.
- [x] Shipment, branch and merchant limits hold under concurrent requests.
- [x] Reports export to CSV, Excel and PDF in the queue with the same rows as on screen.

## Phase 3 — Customer website

Tenant site, CMS, branding, customer registration, online booking, rate calculator, merchant portal, custom domains, languages including right-to-left.

- [x] Every page in section 5 of the brief exists and is editable by the tenant: words, order of sections, SEO title and description, published or draft.
- [x] A new company has a complete website the moment it is approved. Text that needs its own facts or a lawyer is marked "starter text" in the panel, and nothing on the public site claims something the company did not enter or the system did not count.
- [x] A custom domain works only after DNS verification, and one domain can belong to one tenant. An unverified claim never blocks the real owner. The plan's limit holds under parallel requests.
- [x] Merchants see only their own data; merchant employees only what their role allows. Neither reaches the staff panel, and staff accounts do not open the portal.
- [x] A merchant registers, confirms the email address, uploads documents and is approved before the first booking.
- [x] A public booking becomes a real shipment and is trackable. Its price is the price the calculator showed.
- [x] A bulk booking books every row or none, and says which row is wrong.
- [x] Accepting a cancellation or return request moves the shipment by the normal workflow; the merchant sees the answer.
- [x] Uploaded and custom HTML cannot run scripts.
- [x] The public site, tracking, customer account and merchant portal are complete in English, Arabic and Urdu, with a right-to-left layout for the last two. A test fails when a string has no translation.
- [x] Public pages have no accessibility errors that axe can find, at phone, tablet and desktop width, light and dark.

## Phase 4 — Network operations

Riders, vehicles, shifts, dispatch, pickup and delivery runs, proof of delivery, bagging, manifests, linehaul trips, returns, live updates.

- [x] Every parcel has an unbroken custody history from booking to delivery or return: each entry starts with the holder the entry before ended with. A test checks this after every kind of journey.
- [x] A manifest with a missing, extra or damaged parcel cannot be closed until each one is settled by a person with that right.
- [x] A sealed bag cannot change without a recorded reopening and a reason.
- [x] A rider sees and changes only assigned work, and never reaches the staff panel.
- [x] A parcel can be on one open run, in one open bag and on one open manifest at most, also when two people act at the same moment.
- [x] When a company requires a signature, photo, code or location, no path records a delivery without it.
- [x] A run cannot be closed while the rider still holds a parcel or a stop has no result.
- [x] Return to origin, reverse pickup, partial delivery and exchange each complete end to end.
- [x] Automatic assignment follows zone, duty, capacity and workload, says why a parcel was left out, and a person confirms the result.
- [x] The rider limit of the plan holds under parallel requests.
- [x] The live map and boards change without a reload, by WebSocket, and by polling when no WebSocket server runs.
- [x] The rider pages work on a phone at 360 px, in English, Arabic and Urdu.

## Phase 5 — Financial management

Pricing engine, COD, cash handover, settlements, invoicing, accounting, financial reports.

- [x] A table of at least 100 priced examples passes, covering places, slabs, distance, volumetric weight, minimums, surcharges, promotions, tax, currency conversion and rounding.
- [x] A published price list never changes. A new version starts on its date, can be tried on real shipments before, and shipments already booked keep their price lines and the version they came from.
- [x] Debits equal credits for every journal entry and for the whole ledger after a randomised run of 10,000 operations.
- [x] Rider, branch, transit and head office balances equal their ledger accounts at every step.
- [x] Every parcel of a COD shipment passes the eleven steps of the brief, on screen, from booking to a completed settlement.
- [x] The same collection, payment or payout submitted twice, in sequence or in parallel, posts once.
- [x] Posted entries cannot be edited or deleted; reversals restore the balance. A change made directly in the database is found by the audit report.
- [x] Preparer and approver of a settlement must differ. A payout goes only to a bank account that staff have checked.
- [x] A collection is settled once and a charge is invoiced once, also when two people act at the same moment.
- [x] A rider's shortage stays visible until a person with that right decides about it.
- [x] Credit limits and prepaid balances hold under parallel bookings.
- [x] Weekly and monthly invoices are made by the scheduler, once per period, also when it runs twice.
- [x] Every figure on the dashboard and in the financial reports equals the ledger.
- [x] Merchants see their own balances, settlements, invoices, statement and prices only; riders their own cash only.

## Phase 6 — Mobile application

One Flutter app for the riders of every company, for Android and iOS, in `mobile/rider_app`. It talks to a versioned API on each company's own address.

- [x] A full delivery day done without a connection (shift, loading, start, deliveries with signature, photo and cash, a pickup, a failed stop) arrives complete and once after reconnection, checked with the app's own code against a real server.
- [x] Sending the same batch again, or twice at the same moment, changes nothing: one proof, one collection, one ledger entry.
- [x] An action that no longer fits is refused with its reason and waits for staff in a list, with its proof files and any cash the rider reported. It is never dropped silently, on the phone or on the server.
- [x] The time of an offline action is the time it happened, also when the phone's clock is wrong.
- [x] The app cannot get around a rule: required proof, the amount to collect, and scanning are decided by the same server code as on the web pages.
- [x] A photo that was interrupted during upload is sent again without a second copy.
- [x] Location is recorded only while the rider is on shift and not on a break. Points outside of that are refused by the server too, and old ones are deleted.
- [x] The sign-in token is kept in the keystore of the phone and only as a hash on the server. Staff see a rider's phones and can sign one out. Deactivation, a new password and a new email address sign out every phone.
- [x] A rider sees only their own work, and only in their own company.
- [x] Barcodes and QR codes are read with the camera; a number can always be typed.
- [ ] A change of the work reaches the phone by push message. The message holds no personal data. Without a Firebase project the app asks the server by itself, and no screen promises push.
- [x] The app works in English, Arabic and Urdu, right to left, in light and dark, with large text and with a screen reader.
- [x] A plan without the rider app does not let its riders sign in to it.
- [x] The Android package and the iOS app are built from the repository by the CI.

## Phase 7 — Integrations

REST API, webhooks, notifications by email, SMS, WhatsApp, push and in the app, shop integrations, and the framework for carriers.

API
- [x] Every endpoint of section 23 is in the OpenAPI file, and the tests check real responses against that file.
- [x] A key reaches only its own merchant, and only what its scopes allow. Another merchant's or company's numbers answer like numbers that do not exist.
- [x] A key is shown once and stored as a hash. Revoking it, its end date and a suspended merchant stop it at once.
- [x] Repeating a request with the same idempotency key returns the first response, also when both arrive at the same moment. The same key with other content is refused.
- [x] Requests are limited per minute and by the plan per month, and every request is in a log without names, addresses or secrets.
- [x] The PHP, JavaScript and Python examples are run by a test against a real server.

Webhooks
- [x] Webhooks are signed, retried with growing delays, and visible in a log, from which one can be sent again.
- [x] An address inside our own network cannot be called, also not through DNS or a redirect.

Notifications
- [x] Each of the twelve events reaches the right people once, only after the change is saved, and a failing provider never stops the work itself.
- [x] Companies change the texts per event, channel and language, and see a preview. An unknown placeholder is refused.
- [x] Every message is in a log with its state. Delivery codes never appear in a log, a webhook or the panel.
- [x] People switch off what they do not want. The delivery code cannot be switched off.
- [x] A provider without credentials shows "not set up" and cannot be used.

Shops
- [x] The same order arriving twice, by webhook and by import at the same moment, creates one shipment.
- [x] A webhook from a shop without a valid signature changes nothing.
- [x] Tracking number, status, collected cash and returns go back to the shop. What fails is tried again and is visible.
- [x] An order that cannot be booked waits in a list with its reason, and can be put right.

Carriers
- [x] A new carrier is one class. Without credentials no carrier can book, and no screen shows a made-up result.

Outside services
- [ ] Each live provider is tested against its official sandbox before its box in the checklist is ticked: Twilio, WhatsApp, Shopify, WooCommerce, Magento and OpenCart. Done for WooCommerce and OpenCart; the others need accounts.

## Phase 8 — Advanced logistics

Franchises and partners with commissions, international shipping, carriers, support and claims, route optimisation and arrival times, SLA monitoring, and the reports that belong to them. Built in this order, each part finished with its screens, permissions and tests before the next begins.

Franchises and partners
- [x] A franchise has its branches, an owner who signs in and sees only those branches, and agreements with a beginning and an end. An expired agreement earns nothing new.
- [x] Commissions for booking, for delivery, and as a share of revenue are earned once per shipment and rule, also when two people act at the same moment, and are taken back by reversal when the shipment is corrected or cancelled.
- [x] The rule in force on the day of the event counts. A later change does not touch what was earned.
- [x] A statement holds each commission once. Preparer and approver differ. What is paid out, or kept from the cash of the branch, equals the ledger to the cent.
- [x] The franchise dashboard, statement and performance report show equal figures.

International
- [x] A shipment to another country cannot leave its first branch without a complete declaration: goods, HS code, origin, quantity, weight, value, Incoterm.
- [x] Restricted goods are refused or need a document, by country and HS code or word, when booking and again when leaving. The refusal says which rule.
- [x] The commercial invoice and the customs declaration are PDFs whose totals equal the declared goods.
- [x] Duties and taxes are an estimate from rates the company enters, and are called an estimate wherever they are shown.
- [x] Charges, invoices and the ledger stay correct in several currencies, with the rate of the day kept.
- [x] A plan without international shipping can neither quote nor book it.

Carriers
- [x] A shipment is handed to a carrier once, also when the button is pressed twice or the answer is lost.
- [x] Rates of several accounts are compared from real answers. One that does not answer is shown as such and never with a made-up price.
- [x] Label, tracking, cancellation and pickup come from the carrier. Its events move our status by the same rules as staff, and appear in public tracking.
- [x] Local companies without an API can be used by hand: number, price and status are typed in and marked as such.
- [x] A carrier's invoice is compared line by line with what was agreed. Unknown, repeated and dearer lines wait for a decision, and only what was accepted is posted.
- [x] Cash that a partner collected for us, its commission and its charges end in one statement that agrees with the ledger.
- [ ] Each live carrier is tested against its official sandbox before its box in the checklist is ticked: DHL, FedEx, UPS and Aramex. **Open:** the adapters are written and their requests agree with the official descriptions, but none has spoken to the carrier itself. That needs a sandbox account of each.

Support and claims
- [x] Merchants, customers and visitors open tickets; each sees only their own, and never an internal note.
- [x] First answer and solution have due times by priority, counted in the opening hours of the company. Waiting for the customer stops the clock.
- [x] A ticket that is due escalates once per step, to the person or role that the rule names.
- [x] A claim for loss or damage names shipment and amount, is decided by somebody with that right, and is paid once, through the ledger. It cannot exceed the liability set by the company without a further right.

Routes and SLA
- [x] The order of stops is never longer than the one it replaces, keeps time windows where that is possible, and names the stops it could not keep.
- [x] Arrival times come from distance, speed and time per stop, and are corrected as the rider works. With a routing service set up, real roads are used; without one, or when it fails, straight lines, and the screen says which.
- [x] A stop that will be late raises one alert, before it is late.
- [x] Automatic assignment respects capacity, area, workload and time window, and explains its choice.
- [x] SLA and first-attempt figures match samples checked by hand, with holidays and time on hold taken out as the policy says.

## Phase 9 — Commercialisation

How the platform earns money, and how it is kept running. The design is in [MODULES.md](MODULES.md).

Invoices and payments
- [ ] A renewal is invoiced before the period ends, once, however often the job runs. Paying it extends the period; nothing else does.
- [ ] An upgrade in the middle of a period charges the remaining time only, a downgrade becomes credit. Amounts match samples worked out by hand, to the cent.
- [ ] An unpaid renewal leads to the grace period and then to the end of access. Paying the same invoice later opens the company again.
- [ ] A payment reported twice, by a webhook, the return page or a double click, is posted once, also when both arrive together. Money for an invoice that is already settled becomes credit.
- [ ] A declined card is tried again on fixed days, and the owner is told. A refund never exceeds what was paid.
- [ ] A coupon is used no more often than allowed, by the companies and for the goods it names, and its discount adds up over the lines.
- [ ] A company sees and pays only its own invoices. Platform staff who visit a company cannot buy anything for it.

Add-ons and credits
- [ ] An add-on activates, renews and expires by itself, and its feature follows on the next request.
- [ ] Bundled, purchased and complimentary add-ons give the same feature, and only the purchased one costs money.
- [ ] Shipment credits never go below zero under parallel booking. Beyond them, booking stops, unless paying per shipment is agreed; then every shipment beyond is billed once.
- [ ] A carrier connector that is sold separately cannot be used without it, and each parcel booked with it is billed once.

Reports and support
- [ ] Revenue by company and by add-on equals the sum of paid invoice lines less refunds. Profit deducts provider costs. Currencies are never added together.
- [ ] A company can write to the platform, also after its subscription ended. It never sees internal notes or other companies.

Security, privacy and operation
- [ ] With two-factor sign-in on, neither the password, nor a reset link, nor a used code opens an account.
- [ ] What is older than the retention time is deleted, per company, and nothing that the ledger needs.
- [ ] A person's data can be exported, and erased without changing any amount.
- [ ] Deleting a closed company leaves nothing of it except the invoices the platform must keep, and touches no other company.
- [ ] A backup is restored into a clean database and passes a check of the ledger and of every file. A damaged backup is refused.
- [ ] Errors are grouped and shown without secrets or personal data. Slow pages, slow queries, failed jobs and old backups are visible in the admin panel.
- [ ] A release that fails its health check goes back to the one before by itself. Setting up a new server is one command, tried on a clean Ubuntu 24.04.
- [ ] Load test: tracking lookup under 100 ms at the 95th percentile with 10 million shipments.

## Needed from the product owner

| Needed | For | Phase |
|---|---|---|
| Product name, logo and domain | Production branding and DNS | before launch |
| Email provider credentials | Real email delivery | before launch |
| Apple and Google developer accounts, Firebase project | App release, push | 6 |
| Test shops: Shopify (partner account), WooCommerce, Magento, OpenCart | Shop integrations | 7 |
| Twilio account, WhatsApp Business account at Meta with approved templates | SMS and WhatsApp | 7 |
| DHL, FedEx, UPS, Aramex sandbox accounts | Carrier adapters | 7–8 |
| SMS and WhatsApp Business accounts | Messaging | 7 |
| Stripe account (its test mode is enough to begin) | Card payments for subscriptions | 9 |
