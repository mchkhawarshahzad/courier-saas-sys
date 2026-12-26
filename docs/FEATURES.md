# Feature checklist

Every feature in the brief, with the phase that delivers it. A box is ticked only when database, backend, screens, permissions and tests exist and the feature was checked end to end. Section numbers follow the brief.

| Phase | Done | Total |
|---|---|---|
| 1 | 79 | 79 |
| 2 | 64 | 64 |
| 3 | 58 | 58 |
| 4 | 89 | 89 |
| 5 | 110 | 110 |
| 6 | 26 | 27 |
| 7 | 64 | 69 |
| 8 | 58 | 62 |
| 9 | 40 | 41 |
| **All** | **588** | **599** |

## 2. Multi-tenant architecture

- [x] Independent tenant accounts — P1
- [x] Company name, logo and branding — P1
- [x] Independent employees and permissions — P1
- [x] Custom subdomain — P1
- [x] Configurable currency and time zone (tenant default) — P1
- [x] Subscription and usage limits (framework, staff, storage) — P1
- [x] Isolation of queries, cache, files, sessions and jobs — P1
- [x] Documented path to dedicated databases — P1
- [x] Independent branches — P2
- [x] Independent merchants — P2
- [x] Independent shipment records — P2
- [x] Isolation of reports and exports — P2
- [x] Independent customers — P3
- [x] Custom domain support — P3
- [x] White-label customer website — P3
- [x] White-label tracking page — P3
- [x] Configurable languages, including right-to-left — P3
- [x] Independent financial records — P5
- [x] Independent pricing configuration — P5
- [x] Multiple currencies per tenant — P5
- [x] Independent notification templates — P7
- [x] Isolation of APIs — P7
- [x] Independent franchises — P8

## 3. SaaS super admin

- [x] Tenant registration and approval — P1
- [x] Create, suspend, activate and terminate tenants — P1
- [x] Subscription plans — P1
- [x] Free trials — P1
- [x] Monthly and annual subscriptions — P1
- [x] Manual subscription management — P1
- [x] Plan-based feature restrictions (framework) — P1
- [x] Staff limits — P1
- [x] Storage limits — P1
- [x] Per-tenant limit overrides — P1
- [x] Subscription expiration and grace periods — P1
- [x] Monthly recurring revenue — P1
- [x] Annual recurring revenue — P1
- [x] Active and inactive tenants — P1
- [x] Tenant usage (staff, storage, activity) — P1
- [x] System announcements — P1
- [x] Audit logs — P1
- [x] Controlled and audited support access — P1
- [x] Platform settings — P1
- [x] Shipment limits — P2
- [x] Branch limits — P2
- [x] API usage limits — P7
- [x] Global notification settings — P7
- [x] Automated recurring billing — P9
- [x] Invoice and payment history — P9
- [x] Coupons and discounts — P9
- [x] Platform revenue dashboard (cash received) — P9
- [x] Full tenant usage analytics — P9
- [x] Platform support tickets — P9
- [x] Tax by country on platform invoices — P9
- [ ] Card payments through Stripe: tried on a real Stripe account — P9

## 3b. Add-ons, credits and platform profit

- [x] Premium carrier connectors: activation and expiry switch — P7
- [x] Unlimited add-ons — P9
- [x] Add-on pricing in several currencies — P9
- [x] One-time, monthly, annual and usage prices — P9
- [x] Add-on discounts and coupons — P9
- [x] Bundle add-ons with plans — P9
- [x] Complimentary add-ons — P9
- [x] Provider costs and profit margins — P9
- [x] Activation and expiration — P9
- [x] Automatic invoices — P9
- [x] Payment history — P9
- [x] Revenue per tenant — P9
- [x] Revenue per add-on — P9
- [x] Recurring and one-time revenue — P9
- [x] Platform profit and loss — P9
- [x] Paid carrier connectors with individual pricing — P9
- [x] Monthly or per-transaction connector billing — P9
- [x] Additional shipment credits — P9
- [x] Automatic credit usage tracking — P9
- [x] Per-shipment charges — P9
- [x] Prepaid and postpaid packages — P9
- [x] Automatic overage billing — P9

## 4. Company dashboard

- [x] Recent activities — P1
- [x] Setup checklist and plan usage — P1
- [x] Booked, in-transit, out-for-delivery, delivered, failed, returned, pending and delayed counts — P2
- [x] Branch-wise performance — P2
- [x] Daily, weekly and monthly charts — P2
- [x] Operational alerts — P2
- [x] Picked-up shipments — P4
- [x] Rider performance — P4
- [x] Live delivery map — P4
- [x] COD collected — P5
- [x] COD pending settlement — P5
- [x] Merchant outstanding balances — P5
- [x] Revenue and expenses — P5

## 5. Public website and CMS

- [x] Logo — P1
- [x] Brand colours — P1
- [x] Track shipment page with multiple numbers — P2
- [x] Home — P3
- [x] About us — P3
- [x] Services — P3
- [x] Book a shipment — P3
- [x] Rate calculator — P3
- [x] Domestic shipping — P3
- [x] International shipping — P3
- [x] Cash on delivery — P3
- [x] E-commerce shipping — P3
- [x] Branch locator — P3
- [x] Contact us — P3
- [x] FAQ — P3
- [x] Customer support — P3
- [x] Terms — P3
- [x] Privacy — P3
- [x] Prohibited items — P3
- [x] Merchant registration — P3
- [x] Customer login — P3
- [x] Merchant login — P3
- [x] Homepage sections (tracking, quote, services, coverage, statistics, testimonials, banners) — P3
- [x] Homepage builder — P3
- [x] Banner management — P3
- [x] Favicon — P3
- [x] Menu management — P3
- [x] Custom pages — P3
- [x] Footer configuration — P3
- [x] SEO titles and descriptions — P3
- [x] Social links — P3
- [x] Contact information — P3
- [x] Custom domain configuration — P3

## 6. Shipment booking

- [x] Booking from admin panel — P2
- [x] Booking at branch counter — P2
- [x] CSV and Excel import — P2
- [x] Unique, configurable tracking numbers with collision prevention — P2
- [x] Airway bill number — P2
- [x] Barcode and QR code — P2
- [x] Sender and receiver details — P2
- [x] Full address fields — P2
- [x] Service type — P2
- [x] Parcel category — P2
- [x] Pieces, dimensions, actual, volumetric and chargeable weight — P2
- [x] Declared value — P2
- [x] COD amount — P2
- [x] Charges, insurance, fuel, tax, discount and total — P2
- [x] Payment method — P2
- [x] Special instructions — P2
- [x] Merchant order reference — P2
- [x] Pickup schedule — P2
- [x] Expected delivery date — P2
- [x] Assigned branch — P2
- [x] Attachments — P2
- [x] Single- and multi-piece shipments — P2
- [x] Booking from merchant portal — P3
- [x] Booking from public website — P3
- [x] Assigned rider — P4
- [x] Booking through REST API — P7
- [x] Booking from shop integrations — P7

## 7. Lifecycle and tracking

- [x] Configurable status workflow with 22 default statuses — P2
- [x] Events with actor, branch, remarks, attachments and visibility — P2
- [x] Visual tracking timeline — P2
- [x] Invalid transition prevention — P2
- [x] Unauthorised change prevention — P2
- [x] GPS on events — P4
- [x] Notification status on events — P7

## 8. Branches and franchises

- [x] Head office, regional office, hub, sorting centre, branch, franchise office, pickup and delivery centre types — P2
- [x] Branch code, address, GPS, manager, staff, coverage, hours — P2
- [x] Branch shipment inventory — P2
- [x] Incoming and outgoing shipments — P2
- [x] Branch reports — P2
- [x] Assigned riders — P4
- [x] Branch cash accounts — P5
- [x] Franchise registration — P8
- [x] Agreement records — P8
- [x] Commission rules — P8
- [x] Revenue sharing — P8
- [x] Booking commissions — P8
- [x] Delivery commissions — P8
- [x] Franchise balances — P8
- [x] Franchise cash collection — P8
- [x] Settlement statements — P8
- [x] Franchise dashboard — P8

## 9. Hub, bagging and manifests

- [x] Barcode scan at every movement — P4
- [x] Bag creation and numbering — P4
- [x] Bag sealing, opening and closing — P4
- [x] Multiple shipments per bag — P4
- [x] Manifest creation — P4
- [x] Incoming manifest — P4
- [x] Outgoing manifest — P4
- [x] Inter-branch transfers — P4
- [x] Hub-to-hub transfers — P4
- [x] Vehicle dispatch — P4
- [x] Linehaul trips — P4
- [x] Driver assignment — P4
- [x] Vehicle assignment — P4
- [x] Dispatch confirmation — P4
- [x] Receiving confirmation — P4
- [x] Missing shipment detection — P4
- [x] Extra shipment detection — P4
- [x] Damage reporting — P4
- [x] Manifest reconciliation — P4
- [x] Printable manifests — P4
- [x] Chain-of-custody history — P4

## 10. Pricing engine

- [x] Basic flat and weight-slab rates by service — P2
- [x] Country-based — P5
- [x] City-based — P5
- [x] Zone-based — P5
- [x] Distance-based — P5
- [x] Weight-based and slabs — P5
- [x] Volumetric weight — P5
- [x] Domestic pricing — P5
- [x] International pricing — P5
- [x] Express, standard, same-day, next-day and economy services — P5
- [x] COD charges — P5
- [x] Return charges — P5
- [x] Fuel surcharges — P5
- [x] Remote area surcharges — P5
- [x] Insurance — P5
- [x] Taxes — P5
- [x] Minimum charges — P5
- [x] Additional piece charges — P5
- [x] Merchant-specific pricing — P5
- [x] Contract pricing — P5
- [x] Promotional discounts — P5
- [x] Effective and expiry dates — P5
- [x] Currency conversion — P5
- [x] Rate card version history — P5
- [x] Quotation calculator — P5
- [x] Test before publishing — P5
- [x] Permanent breakdown per shipment — P5

## 11. Merchant portal

- [x] Merchant records and approval by staff — P2
- [x] Merchant registration — P3
- [x] Business verification — P3
- [x] Account approval — P3
- [x] Company profile — P3
- [x] Merchant employees — P3
- [x] Merchant permissions — P3
- [x] Shipment booking — P3
- [x] Bulk booking — P3
- [x] CSV and Excel import — P3
- [x] Address book — P3
- [x] Saved pickup addresses — P3
- [x] Saved recipients — P3
- [x] Label printing — P3
- [x] Tracking — P3
- [x] Pickup requests — P3
- [x] Cancellation requests — P3
- [x] Return requests — P3
- [x] Multiple stores and warehouses — P3
- [x] Reports and exports — P3
- [x] COD dashboard — P5
- [x] COD settlement history — P5
- [x] Invoice downloads — P5
- [x] Account statements — P5
- [x] Outstanding balance — P5
- [x] Rate card — P5
- [x] API credentials — P7
- [x] Webhook configuration — P7
- [x] Notifications — P7
- [x] Support tickets — P8

## 12. Rider management

- [x] Rider registration — P4
- [x] Employee identification — P4
- [x] Branch assignment — P4
- [x] Vehicle assignment — P4
- [x] Working shifts — P4
- [x] Availability — P4
- [x] Pickup assignments — P4
- [x] Delivery assignments — P4
- [x] Route planning (ordered stops) — P4
- [x] Daily schedule — P4
- [x] Shipment scanning — P4
- [x] Delivery confirmation — P4
- [x] Failed delivery reporting — P4
- [x] Rider performance — P4
- [x] Attendance — P4
- [x] Delivery history — P4
- [x] COD collection — P5
- [x] Cash handover — P5
- [x] Delivery commission — P5
- [x] Live location in working periods — P6

## 13. Flutter rider app

- [x] Secure login — P6
- [x] Dashboard — P6
- [x] Assigned pickups — P6
- [x] Assigned deliveries — P6
- [x] Barcode scanner — P6
- [x] QR scanner — P6
- [x] Navigation — P6
- [x] Delivery route — P6
- [x] Recipient contact — P6
- [x] Delivery instructions — P6
- [x] OTP verification — P6
- [x] Electronic signature — P6
- [x] Delivery photo — P6
- [x] GPS capture — P6
- [x] COD collection — P6
- [x] Payment confirmation — P6
- [x] Failed delivery reason — P6
- [x] Return collection — P6
- [x] Daily cash summary — P6
- [x] Offline operation — P6
- [x] Automatic sync — P6
- [ ] Push notifications — P6
- [x] Delivery history — P6
- [x] Duplicate delivery and COD prevention in sync — P6

## 14. Proof of delivery

- [x] Recipient name — P4
- [x] Signature — P4
- [x] Delivery OTP — P4
- [x] Photograph — P4
- [x] GPS — P4
- [x] Timestamp — P4
- [x] Rider identification — P4
- [x] Notes — P4
- [x] Downloadable PDF — P4
- [x] Mandatory proof settings per tenant — P4
- [x] Collected COD amount — P5

## 15. Cash on delivery

- [x] Eleven-step COD lifecycle — P5
- [x] COD receivable — P5
- [x] COD collected — P5
- [x] Rider balance — P5
- [x] Branch balance — P5
- [x] Head office balance — P5
- [x] Cash in transit — P5
- [x] Merchant payable — P5
- [x] Settlement batches — P5
- [x] Partial settlements — P5
- [x] Approval workflow — P5
- [x] Bank transfer reference — P5
- [x] Bank payment export — P5
- [x] Payout statements — P5
- [x] COD deductions — P5
- [x] Return charges — P5
- [x] Adjustments — P5
- [x] Discrepancies — P5
- [x] Shortage and excess — P5
- [x] Reconciliation reports — P5
- [x] Multi-currency settlements — P5
- [x] Immutable transaction history — P5

## 16. Finance and accounting

- [x] Decimal money type (no floats) — P1
- [x] Chart of accounts — P5
- [x] Accounts receivable — P5
- [x] Accounts payable — P5
- [x] Cash book — P5
- [x] Bank accounts — P5
- [x] Income — P5
- [x] Expenses — P5
- [x] Journal entries — P5
- [x] Merchant invoices — P5
- [x] Credit notes — P5
- [x] Debit notes — P5
- [x] Receipts — P5
- [x] Payment allocation — P5
- [x] Tax configuration — P5
- [x] Credit limits — P5
- [x] Prepaid wallets — P5
- [x] Postpaid accounts — P5
- [x] Automatic invoicing — P5
- [x] Weekly and monthly billing — P5
- [x] COD invoice compensation — P5
- [x] Profit and loss — P5
- [x] Revenue by branch — P5
- [x] Revenue by service — P5
- [x] Outstanding balances — P5
- [x] Audit reports — P5
- [x] Double-entry posting — P5
- [x] Correction by reversal only — P5

## 17. Returns

- [x] Return to origin — P4
- [x] Customer refusal — P4
- [x] Incorrect address — P4
- [x] Customer unavailable — P4
- [x] Rescheduling — P4
- [x] Damaged parcel — P4
- [x] Exchange shipment — P4
- [x] Reverse pickup — P4
- [x] Partial delivery — P4
- [x] Partial return — P4
- [x] Return authorisation — P4
- [x] Return manifests — P4
- [x] Merchant return confirmation — P4
- [x] Return tracking — P4
- [x] Return inventory — P4
- [x] Return performance report — P4
- [x] Return charges — P5

## 18. Dispatch

- [x] Unassigned shipment list — P4
- [x] Available riders — P4
- [x] Manual assignment — P4
- [x] Delivery zones — P4
- [x] Multi-stop routes — P4
- [x] Vehicle capacity — P4
- [x] Rider workload — P4
- [x] Priority shipments — P4
- [x] Delivery time windows — P4
- [x] Reassignment — P4
- [x] Route history — P4
- [x] Map of shipment locations — P4
- [x] Rule-based automatic assignment — P4
- [x] Route optimisation — P8
- [x] Estimated delivery time — P8
- [x] Route progress — P8
- [x] Delayed delivery alerts — P8

## 19. Notifications

- [x] Transactional platform email (sign-up, approval, invitation, reset, suspension, expiry) — P1
- [x] Email with tenant provider — P7
- [ ] SMS — P7
- [ ] WhatsApp Business — P7
- [ ] Push — P7
- [x] In-app — P7
- [x] Webhooks — P7
- [x] Twelve shipment and finance events — P7
- [x] Tenant templates — P7
- [x] Template languages — P7
- [x] Provider configuration — P7
- [x] Delivery logs — P7
- [x] Retries — P7
- [x] Preferences — P7

## 20. International

- [x] Countries and international destinations on bookings — P2
- [x] International zones — P8
- [x] Customs declaration — P8
- [x] Commercial invoice — P8
- [x] HS codes — P8
- [x] Country of origin — P8
- [x] Declared commodity value — P8
- [x] Customs documents — P8
- [x] Duties and taxes — P8
- [x] Incoterms — P8
- [x] Restricted commodity rules — P8
- [x] Carrier handover — P8
- [x] International tracking events — P8
- [x] Multi-currency billing — P8
- [x] Exchange rate history — P8

## 21. Carriers and partners

- [x] Carrier adapter framework — P7
- [x] Carrier account configuration — P7
- [ ] DHL — P8
- [ ] FedEx — P8
- [ ] UPS — P8
- [ ] Aramex — P8
- [x] Local couriers — P8
- [x] Third-party logistics — P8
- [x] Regional partners — P8
- [x] Rate comparison — P8
- [x] Carrier booking — P8
- [x] Label generation — P8
- [x] Tracking sync — P8
- [x] Cancellation — P8
- [x] Pickup scheduling — P8
- [x] Carrier invoice reconciliation — P8
- [x] Partner commission — P8
- [x] Partner settlement — P8

## 22. E-commerce

- [x] WooCommerce — P7
- [ ] Shopify — P7
- [ ] Magento / Adobe Commerce — P7
- [x] OpenCart — P7
- [x] Custom PHP sites — P7
- [x] Generic REST — P7
- [x] Automatic order import — P7
- [x] Manual order import — P7
- [x] Shipment creation — P7
- [x] Tracking number sync — P7
- [x] Order status sync — P7
- [x] COD sync — P7
- [x] Return sync — P7
- [x] Webhook processing — P7
- [x] Duplicate order prevention — P7
- [x] Integration logs — P7
- [x] Failed sync retry — P7

## 23. Developer API

- [x] Authentication — P7
- [x] Create shipment — P7
- [x] Bulk create — P7
- [x] Track — P7
- [x] Cancel — P7
- [x] Pickup requests — P7
- [x] Rate quotation — P7
- [x] Labels — P7
- [x] Proof of delivery — P7
- [x] COD statements — P7
- [x] Settlements — P7
- [x] Invoices — P7
- [x] Branch locations — P7
- [x] Webhook subscriptions — P7
- [x] API keys — P7
- [x] Scoped permissions — P7
- [x] Rate limiting — P7
- [x] Idempotency — P7
- [x] Request logs — P7
- [x] Versioning — P7
- [x] OpenAPI documentation — P7
- [x] PHP, JavaScript and Python examples — P7
- [x] Webhook signatures — P7
- [x] Retry policies — P7

## 24. Roles

- [x] Platform super admin — P1
- [x] 19 default tenant roles — P1
- [x] Granular role-based access control — P1
- [x] Custom roles and permissions — P1
- [x] Branch and region data scope — P2

## 25. Reports

- [x] Booking — P2
- [x] Delivery — P2
- [x] Undelivered — P2
- [x] Ageing — P2
- [x] Delayed — P2
- [x] Lost and damaged — P2
- [x] Branch performance — P2
- [x] CSV export — P2
- [x] Excel export — P2
- [x] PDF export — P2
- [x] Merchant performance — P3
- [x] Returns — P4
- [x] Hub performance — P4
- [x] Rider performance — P4
- [x] Route performance — P4
- [x] Delivery success rate — P4
- [x] First-attempt rate — P4
- [x] COD collection — P5
- [x] COD outstanding — P5
- [x] COD settlement — P5
- [x] Rider cash reconciliation — P5
- [x] Branch cash reconciliation — P5
- [x] Revenue — P5
- [x] Expenses — P5
- [x] Profitability — P5
- [x] Invoices — P5
- [x] Tax — P5
- [x] Customer outstanding — P5
- [x] Franchise performance — P8
- [x] SLA compliance — P8

## 26. Support and claims

- [x] Customer tickets — P8
- [x] Shipment complaints — P8
- [x] Missing parcel claims — P8
- [x] Damage claims — P8
- [x] Compensation requests — P8
- [x] Internal notes — P8
- [x] Communication history — P8
- [x] Attachments — P8
- [x] Assignment — P8
- [x] Priorities — P8
- [x] SLA tracking — P8
- [x] Escalation rules — P8
- [x] Resolution history — P8

## 27. Interface

- [x] Professional dashboard — P1
- [x] Responsive sidebar — P1
- [x] Collapsible navigation — P1
- [x] Light and dark mode — P1
- [x] Modern typography — P1
- [x] Consistent spacing — P1
- [x] Responsive tables — P1
- [x] Filters — P1
- [x] Global search — P1
- [x] Quick actions — P1
- [x] Keyboard shortcuts — P1
- [x] Status badges — P1
- [x] Interactive charts — P1
- [x] Loading indicators — P1
- [x] Empty states — P1
- [x] Form validation — P1
- [x] Confirmation dialogs — P1
- [x] Toast notifications — P1
- [x] Accessible components — P1
- [x] Mobile-friendly layouts — P1
- [x] Printable documents — P2
- [x] Saved advanced filters — P2

## 28. Plans

- [x] Free trial, Starter, Professional, Business and Enterprise (editable demo plans) — P1
- [x] Configurable values for all 13 limits — P1
- [x] Enforced: staff, storage, white-label branding — P1
- [x] Enforced: monthly shipments, branches, merchants — P2
- [x] Enforced: custom domains — P3
- [x] Enforced: riders — P4
- [x] Enforced: mobile applications — P6
- [x] Enforced: API requests, e-commerce integrations — P7
- [x] Enforced: advanced reports, international shipping — P8

## 30. Reliability

- [x] Transactions with row locks for state changes — P1
- [x] Job retries — P1
- [x] Failed job handling — P1
- [x] Scheduled tasks — P1
- [x] Application logging — P1
- [x] Audit trail — P1
- [x] Health checks — P1
- [x] Pagination — P1
- [x] Large CSV imports — P2
- [x] Queued report generation — P2
- [x] Dashboard caching — P2
- [x] Duplicate financial request prevention — P5
- [x] Database backups — P9
- [x] File backups — P9
- [x] Restore documentation with tested restore — P9
- [x] Error monitoring — P9
- [x] Performance monitoring — P9
- [x] Configurable data retention — P9
- [x] Privacy controls (export, erasure) — P9
- [x] Two-factor sign-in — P9
- [x] Load testing — P9

## 31–32. Delivery

- [x] Architecture document — P1
- [x] Database design — P1
- [x] Module and workflow documentation — P1
- [x] Roadmap — P1
- [x] Acceptance criteria — P1
- [x] Progress document — P1
- [x] Tenant isolation tests — P1
- [x] Responsive tests — P1
- [x] Installation guide — P1
- [x] Deployment guide — P1
- [x] Demo data — P1
- [x] Status transition tests — P2
- [x] Pricing tests — P5
- [x] COD reconciliation tests — P5
- [x] Duplicate payment tests — P5
- [x] Ledger balance tests — P5
- [x] Mobile sync tests — P6
- [x] API response tests — P7
- [x] Tenant onboarding wizard extensions (data import, sample shipment) — P9
- [x] Deployment automation — P9
- [x] Production readiness review — P9
