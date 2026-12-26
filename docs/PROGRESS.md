# Progress

| Phase | State | Features |
|---|---|---|
| 1. Foundation | **Complete** | 79 of 79 |
| 2. Courier operations | **Complete** | 64 of 64 |
| 3. Customer website | **Complete** | 58 of 58 |
| 4. Network operations | **Complete** | 89 of 89 |
| 5. Financial management | **Complete** | 110 of 110 |
| 6. Mobile application | **Built.** Push waits for a Firebase project | 26 of 27 |
| 7. Integrations | **Built.** Five services wait for accounts to try them with | 64 of 69 |
| 8. Advanced logistics | **Built. Four carriers are still to be tried** with sandbox accounts | 58 of 62 |
| 9. Commercial SaaS | **Built.** Card payments wait for a Stripe account to try them with | 40 of 41 |

## Phase 1

### How each criterion was checked

| Criterion | Evidence |
|---|---|
| Queries without a tenant throw; tenant A cannot reach tenant B | `TenantIsolationTest`: every model, route binding, jobs, cache, files, sessions, links, search, audit log. One test finds new tables by itself, so later phases are covered |
| MySQL rejects raw cross-tenant writes | `TenantIsolationTest`, plain SQL against composite foreign keys |
| Sign-up to finished setup | `SignupAndLifecycleTest` and the browser test `company-life.flow` |
| Suspension, expiry and termination act on the next request | `SignupAndLifecycleTest`, `SubscriptionTest`, browser test |
| Plans and limits are data | `PlatformPanelTest`, `LimitsTest`, browser test |
| Limits hold under concurrent requests | `ConcurrencyTest` starts real parallel processes |
| Roles, escalation, last owner | `PermissionsTest`. Every default role is tried on every page, and every panel route must check a permission |
| Support access | `SupportAccessTest`, browser test |
| Dashboard figures | `PlatformPanelTest`, `SubscriptionTest` |
| Screens at 360, 768, 1024 and 1440 px, light and dark | `pages.spec` opens every page and checks width, script errors and WCAG 2.2 AA rules with axe |

Installation and deployment guides were followed on a fresh clone in production mode, behind NGINX with TLS and PHP-FPM, with a worker and the scheduler.

### Defects found by these checks and fixed

- Six simultaneous invitations could pass a limit of two free places, because MySQL's default isolation level showed each request an old count. Connections now use `READ COMMITTED`.
- `TRUSTED_PROXIES` was ignored once configuration was cached.
- Some brand colours gave text or selected menu items too little contrast.
- The NGINX file used a directive that Ubuntu 24.04's version does not know.

### Known limits

- Email, S3 storage and DNS were not tried against live providers. Email was checked in the log. S3 uses Laravel's own driver and needs your bucket to be tested.
- Axe finds many accessibility problems, not all. No screen reader test by a person has been done.
- Online payment, invoices, coupons and add-ons came in Phase 9.
- Two-factor sign-in came in Phase 9.
- The interface is in English. Text shown to companies is ready for translation; languages come in Phase 3.
- Limits for later features (API calls and so on) can be set now and say on screen from which phase they apply.
- Only tables used by finished phases are migrated. The rest are designed in [DATABASE.md](DATABASE.md) and arrive with their phase.

## Phase 2

### How each criterion was checked

| Criterion | Evidence |
|---|---|
| Configurable tracking numbers, no duplicates | `TrackingNumberTest`, `NetworkTest`. `ConcurrencyTest` takes 100,000 numbers in four parallel processes |
| Only allowed status changes; a double update records one event | `ShipmentStatusTest` tries every pair of the 22 statuses, for shipments between branches and within one. `ConcurrencyTest` sends the same change five times at once |
| Office, counter and file give the same booking | `BookingTest` compares every stored value, charge and piece |
| 50,000-row import | Run once with a real worker: 49,500 booked, 500 faulty rows listed, no duplicate number. `ImportTest` covers errors by row, retry after a crash and stopping at the plan limit |
| Labels and airway bills scan | The browser test prints them and reads barcodes and QR codes back with `zbarimg` |
| Branch staff see only their branches | `BranchScopeTest`: lists, addresses, search, reports, printing, status changes |
| Public tracking | `TrackingTest`: no names, addresses, remarks or amounts; 30 requests a minute per address |
| Dashboard equals reports | `ReportTest` compares every counter with the report and with the list it opens |
| Charges to the smallest unit; old prices stay | `BookingTest`, exact amounts |
| Limits under concurrent requests | `ConcurrencyTest` for shipments, branches and merchants |
| Exports equal the screen | `ReportTest`: all reports in CSV and Excel row by row; PDF by row count |

Screens were opened at 360, 768, 1024 and 1440 px, partly in dark mode, and checked with axe like those of Phase 1.

### Measured

One company with about 50,000 shipments, on a 4-core machine with PHP's built-in server and other work running:

| What | Time |
|---|---|
| Import: read and check 50,000 rows, one worker | 137 s. Afterwards the rule check per row went from 2.8 to 1.4 ms; the full run was not repeated |
| Import: book 49,500 rows, one worker | 151 s |
| Dashboard | 214 ms |
| Shipment list and filters | 44–60 ms, 237 ms for a search on a two-word name |
| Reports on screen | 46–232 ms |
| Public tracking | 29 ms |
| Export of 49,642 rows | 6 s CSV, 11 s Excel |

These figures come from live queries on indexes. The daily summary tables in the design are not needed at this size; they stay an option if a company's reports become slow.

### Defects found by these checks and fixed

- Discount and tax lines were shown but missing from the total.
- The very first bookings of a new company, made at the same moment, could end in a database deadlock.
- The list of faulty import rows could not be downloaded.
- Decimals per currency came from the server's ICU library, and versions disagree: some round Pakistani rupees to whole rupees. They now follow ISO 4217 in the code, so every server charges the same.

### Known limits

- Codes were read from screen images of the printed pages, not from paper. Try your own label printer and scanner.
- PDF exports hold up to 2,000 rows. CSV and Excel have no such limit.
- Weights, prices and countries stay as booked. A wrong one means cancelling and booking again; price adjustments come with invoicing in Phase 5.
- Cash on delivery is recorded and printed; collecting and settling it is Phase 5.
- Merchants are added by staff. Their own sign-up and portal are Phase 3, as is the address book.

## Phase 3

### How each criterion was checked

| Criterion | Evidence |
|---|---|
| Every page exists and is editable | `WebsiteTest` opens all 20 pages of a new company, edits one and checks title, words, order and search text. The browser test builds a page and sees it live |
| Nothing claimed that nobody entered | Figures and coverage are counted from records (`WebsiteTest`). A new site has no testimonials, phone number or social links; pages with our text are marked "Example text" in the panel |
| Own domains | `DomainTest`: proof before use, two companies claiming one name, a domain that moved away, plan limit. `ConcurrencyTest` for five claims at once |
| Merchants and customers see only their own | `MerchantPortalTest`, `WebBookingTest`: pages, labels, files, addresses, requests, search, reports, imports. Each account type is refused in the other areas |
| Registration, documents, approval, first booking | `MerchantPortalTest`, and in the browser with a real file and the emailed link |
| Calculator price is the booking price | `WebBookingTest` compares calculator, quote and stored total |
| Bulk booking is all or nothing | `MerchantPortalTest`; the browser test pastes spreadsheet cells and corrects a marked row |
| Requests follow the workflow | `MerchantPortalTest`: pickup, cancellation, return, double requests, declined, answered twice |
| No scripts in content | `WebsiteTest`: script tags, event attributes, `javascript:` links and SVG uploads |
| English, Arabic, Urdu | `TranslationTest` reads every text in the code and opens every public and portal screen in both languages. It fails on a missing translation |
| Accessibility and sizes | `pages.spec` opens every page at 360, 768, 1024 and 1440 px, partly dark, with axe |

### Defects found by these checks and fixed

- The language menu opened behind the page header, so it could not be clicked.
- A new default address removed the mark from itself, which left an address book without a default.
- In the "New page" dialog the title field had no name for screen readers.
- PHP 8.3's JIT compiler, turned on in the CI image, crashed the web server under test. It is now off in the tests and in `deployment/php-fpm.conf`.
- In right-to-left pages an address such as "50 Canal View" was shown as "Canal View 50".

### Known limits

- Arabic and Urdu were written without a native speaker. Have one read them before launch.
- The example terms and privacy text are a starting point, not legal advice. Each company must have its own checked.
- Custom domains were tested with prepared DNS answers, not real ones. The NGINX files and `certificates.sh` were run together with a stand-in for certbot, so Let's Encrypt itself was not called. Try one real domain on your server.
- The branch map uses OpenStreetMap's public tiles. This environment could not reach them, so the map was checked with stand-in tiles. For heavy traffic, use a paid tile provider.
- Visitors get their confirmation on screen, with a link that works for 30 days. Confirmation by email, SMS or WhatsApp comes with notifications in Phase 7.
- Cash on delivery can be asked for by merchants only. The portal's COD balance, settlements, invoices and statements are Phase 5; API keys and webhooks Phase 7.
- The staff panel is in English. The public website, tracking, customer account and merchant portal are translated.
- The merchant performance report shows shipments, deliveries and charges. Profit per merchant comes with accounting in Phase 5.

## Phase 4

### How each criterion was checked

| Criterion | Evidence |
|---|---|
| Unbroken custody history | `DispatchTest`, `HubTest` and `ReturnsTest` compare every entry with the one before after each kind of journey: delivery, failed attempts, bag and hub, missing and found again, all four kinds of return |
| Differences must be settled | `HubTest`; `NetworkScreensTest` also refuses a person without that right |
| Sealed bags | `HubTest`: no change without reopening and a reason |
| Riders see only their own work | `NetworkScreensTest`: another rider, another branch and another company try every address of a run, stop, rider, vehicle, area, bag, manifest, trip and return |
| One open run, bag and manifest per parcel | Unique keys in MySQL. `ConcurrencyTest` assigns one parcel to four riders and scans one arrival five times at the same moment |
| Required proof on every path | `DispatchTest`: on a run, at the counter and for a return |
| Closing a run | `DispatchTest`, `NetworkScreensTest` |
| Returns, reverse pickup, partial delivery, exchange | `ReturnsTest`, `DispatchTest` |
| Proposed riders | `DispatchTest`: area, duty, capacity, workload, and the reason why a parcel was left out |
| Rider limit | `ConcurrencyTest`, six at once for four places |
| Live pages | The browser test `network.flow` delivers on a phone while the office page, untouched, shows the result. Tried once behind NGINX (1 s) and once without Reverb (20 s) |
| Rider pages on a phone, three languages | `pages.spec` at 360 px with axe, `TranslationTest` |

The upgrade was tried on a database filled by the Phase 3 version: every piece got the right holder, and work went on from there.

### Defects found by these checks and fixed

- With the live server down, assigning or delivering answered with an error although the work was saved. Pages now fall back to asking, and nobody notices.
- A rider on duty was shown as off duty as soon as the next day's shift was planned.
- A page that refreshed itself could empty a field somebody was filling in.
- The shipment page offered a next step while the parcel was on a run or manifest, and then refused it.
- Riders standing at the same place covered each other on the map.
- A rider could not open the page of a finished delivery with a signature.
- A price still being calculated when a booking was saved could wipe the message "Booked …". Requests a page sends by itself no longer write back the session they read (`SessionTest`).

### Known limits

- A rider works in the phone's browser and needs a connection. The app with offline work, camera scanning and location in the background is Phase 6. Until then a phone sends its place while the run is open on it, and with every result. A Bluetooth or USB scanner works as a keyboard.
- The amount a rider collected is recorded with the proof. Handing in cash, balances and settlement are Phase 5. The charge of a return is recorded, and invoiced in Phase 5.
- The delivery code goes out by email, or is read out by the branch. SMS and WhatsApp come in Phase 7.
- Stops are sorted by priority, time window and the shortest next distance in a straight line. Real roads and traffic are Phase 8.
- Without a position, an address is matched to an area by postcode or city. Looking up positions from addresses needs a geocoding service (Phase 8).
- The new Arabic and Urdu texts, like the earlier ones, need a native reader.

## Phase 5

### How each criterion was checked

| Criterion | Evidence |
|---|---|
| Table of priced examples | `PricingTest`: 132 examples, worked out by a separate script with exact fractions |
| Published versions never change | `PricingTest`: refused by the model, the next version starts on its day, booked shipments keep their lines. The browser test `finance.flow` publishes a price and sees it charged |
| Debits equal credits | `LedgerTest`: 10,000 random postings in three currencies, in four runs with different seeds, compared with a separate count in whole cents |
| Rider, branch, transit and head office balances | `CashTest` compares the accounts after every step |
| Eleven steps, on screen | `finance.flow` in the browser: counter, rider's phone, cash desk, settlement by two people, payout, merchant portal. `CashTest` and `FinanceScreensTest` add the transfer to the bank |
| Twice submitted, posted once | `MoneyRaceTest`: four processes at the same moment hand in, count, settle, pay out, record and refund |
| Entries cannot change | `LedgerTest`: refused by the model, and an amount changed with SQL is found by the check |
| Two people; checked accounts | `CashTest`, `FinanceScreensTest` |
| Settled once, invoiced once | `MoneyRaceTest`, unique keys in MySQL |
| Shortage stays visible | `CashTest` |
| Limits and prepaid balances | `MoneyRaceTest`: five bookings at once, two and three fit |
| Scheduled invoices | `FinanceReportTest`: weekly and monthly, in the company's time zone, run twice; `MoneyRaceTest`: run four times at once |
| Figures equal the ledger | `FinanceReportTest` compares the money reports and the dashboard with sums over the journal lines |
| Own money only | `FinanceScreensTest`, `FinanceReportTest`: another branch, merchant, rider and company |

The upgrade was tried on a database filled by the Phase 4 version: rates became price lists, open shipments were charged, and deliveries, cash and settlements went on with the books in balance.

Every page was opened in the browser at five sizes and in both colour schemes, with axe. The books of the three demo companies, about a month of work each, pass the check.

### Defects found by these checks and fixed

- A platform administrator could not create a company any more: its first price list named the administrator as one of the company's own people.
- A merchant could not open an invoice that contained a shipment.
- A rider could not be saved by somebody without access to finance, because the pay fields were required although they were not shown.
- Cash that receivers still had to pay was shown nowhere.
- City names on invoices went through the translation.
- Amounts broke after the currency in narrow boxes.
- Some messages stayed English for Arabic and Urdu users, among them what a rider must still do for a proof of delivery. The translation test did not see texts chosen inside a call; now it does. "Apply" on filters was translated as applying for a job.
- The rider's menu broke into two rows when "Cash" was added.

### Known limits

- Bank transfers are carried out in the company's own bank: the program writes a file with the payouts and records the reference. There is no connection to a bank, and no import of bank statements. Card payments and payment links come in Phase 9.
- The bank file is a plain CSV. Banks with a format of their own need a converter.
- Exchange rates are typed in. Fetching them is Phase 8.
- Distance prices use the straight line between two positions. Road distance is Phase 8.
- A shipment delivered before this version has no collection in the ledger. Such cash is settled outside the program; see [DEPLOYMENT.md](DEPLOYMENT.md).
- The rider's pay is a fixed amount for each delivery and pickup. Payroll is not part of the product.
- Tax reports list what was charged and paid. Filing in the format of a country's tax office is not included.
- Same-day, next-day and economy services are prepared for new companies and switched off until they have prices. Companies from before this version add them under Services.
- The new Arabic and Urdu texts need a native reader, like the earlier ones.

## Phase 6

### How each criterion was checked

| Criterion | Evidence |
|---|---|
| A day without a connection arrives complete and once | `RiderAppSyncTest`: the app's own code works through a day of 12 actions with no connection against a real server, then every answer is lost once. `RiderAppTest` covers the server side |
| The same batch again, or at the same moment | `RiderAppRaceTest`: four processes at once. One proof, one collection, one ledger entry; keys in MySQL |
| Refused actions wait for staff | `RiderAppTest`, `RiderAppSyncTest`: with files and the cash reported. Staff record it again or settle it, and the rider sees the answer |
| Time of an offline action, wrong clock | `RiderAppTest` |
| No way around a rule | `RiderAppTest`: the app calls the same code as the web pages |
| Interrupted uploads | `RiderAppTest`, `core_test` |
| Location only on shift, not in breaks | `RiderAppTest` (the server throws other points away), `screens_test` (the app does not ask for them) |
| Token, phones, sign-out by staff | `RiderAppTest`; `phone_test` for the keystore |
| Own work only | `RiderAppTest`: another rider and another company |
| Barcodes and QR codes | `phone_test` reads a label printed by the platform; `screens_test` for typing |
| Three languages, both colour schemes, large text, labels | `screens_test`, `texts_test`, `theme_test`; the pictures were looked at |
| A plan without the app | `RiderAppTest` |
| Packages from the repository | CI jobs for Android and iOS |

`phone_test` is the app on an Android emulator and an iPhone simulator, with the real keystore, database, location and signature. On Android it also takes a photo and starts the scanner's camera. A simulator of an iPhone has no camera, and cannot run the code reader of Google's library, so reading codes on an iPhone is still to be tried on a real one. Both runs pass.

### Defects found by these checks and fixed

- One file missing on the phone kept the app sending the same batch for ever.
- Work saved at the moment a sending failed waited for the next minute instead of being tried again.
- The signature moved the page instead of drawing.
- Some brand colours made text hard to read. The app now adjusts them, and a test covers every pair of colours.
- Between 19:00 and midnight UTC a pickup could be planned for the wrong day in companies whose day had already changed.

### Not finished: needs something from outside

- **Push messages** are written on both sides, and tested against a stand-in for Google's service. They have never reached a phone, because that needs a Firebase project. The feature stays open in the checklist until one has arrived. Until then the app asks for new work every minute while it is open, and says so.
- **Real phones.** No test replaces a day on the road: scanning in poor light, photos on an iPhone, the location with the screen off, battery. [DEPLOYMENT.md](DEPLOYMENT.md) lists what to try.
- **The stores** need developer accounts at Google and Apple. The Android package made by the CI is signed with a test key.

### Known limits

- Signing in, a new delivery code and handing in cash need a connection.
- A delivery code entered without a connection is checked when it arrives. If it is wrong, the delivery goes to staff.
- The map of the route needs a connection the first time an area is shown. Without one the stops are still listed in order.
- iOS shows its questions for permission with an English explanation.
- On Android 13 and later a rider can refuse notifications. The location then works, but Android shows its notice only in the list of active apps.
- The new Arabic and Urdu texts need a native reader, like the earlier ones.

## Phase 7

### How each criterion was checked

| Criterion | Evidence |
|---|---|
| Every endpoint described, real answers checked | `ApiTest` compares each answer with the OpenAPI file and the file with the routes |
| A key reaches only its merchant and scopes; shown once, stopped at once | `ApiTest`, `WebhookTest` |
| The same key of a request twice, also at the same moment | `ApiTest`; `ApiRaceTest` with parallel processes |
| Limits and the log | `ApiTest` |
| Examples in PHP, JavaScript and Python | `ApiClientsTest` runs the files and the examples of the page against a real server |
| Webhooks signed, repeated, visible, not into our network | `WebhookTest` |
| Twelve events, once, after the change is saved | `MessagingTest` |
| Texts, preview, unknown placeholders, preferences, the delivery code in no record | `MessagingTest` |
| One order, one shipment | `ShopTest`; `ShopRaceTest` lets one order arrive six ways at once |
| Signatures of shops, what goes back, repeating, the waiting list | `ShopTest` |
| Carriers | `CarrierTest`: the adapter for partners books from one company to another through the real API |

**With real shops.** WooCommerce 5.9 on WordPress and OpenCart 4.1 were installed and connected through the portal. Orders arrived by the shops' own webhooks, were booked once, and the shops showed the tracking number, the delivery, the collected cash and the return. An order without a phone number waited and went through once corrected.

### Defects found by these checks and fixed

- The office page of a run did not show the first result of the day, because the panel for results was not there to be filled. Its state did not follow either.
- An error page that OpenCart sent with a success code was taken for a success.
- No worker in the deployment file served the queue for shops and webhooks, so a live server would have sent nothing. A test now compares the queues in the code with the workers in the files, and also that long jobs get enough time.
- Names of goods from WooCommerce came with HTML codes in them.
- The code boxes of the developer page could not be scrolled with the keyboard, and the tick boxes in the table of messages were too small to hit.

### Not finished: needs something from outside

These are written and tested against recorded or stand-in answers, but have never spoken to the real service. Their boxes in the checklist stay open until they have.

| Feature | What was checked | Needed |
|---|---|---|
| SMS (Twilio) | requests, signatures, reports of delivery | a Twilio account; its test credentials are enough to begin |
| WhatsApp Business | templates, signatures, reports of delivery | a Meta business account with a test number |
| Push | a message made by the server is decrypted as a browser would | a server on the internet, a browser and the push service behind it; for the rider app, Firebase |
| Shopify | every request is valid against Shopify's official schema | a development store |
| Magento / Adobe Commerce | the signature equals that of another OAuth library | a test shop |

### Known limits

- Messages are sent at least once: a crash at the wrong moment can repeat one.
- Error texts that come from a shop, a carrier or a provider are shown as they are, in English.
- The documentation of the API is in English.
- The OpenCart extension is for version 4.1.
- The new Arabic and Urdu texts need a native reader, like the earlier ones.

## Phase 8

### How each criterion was checked

| Criterion | Evidence |
|---|---|
| Franchises: agreements, commissions once, taken back by reversal, statements equal to the ledger | `PartnerTest`; `MoneyRaceTest` with parallel processes |
| A parcel leaves the country only with complete papers; restricted goods; estimates called estimates; several currencies | `CustomsTest` |
| Handed to a carrier once; prices from real answers; label, tracking, cancellation, pickup; invoice line by line | `CarrierTest`, against the real API of a second company on the platform; `MoneyRaceTest` |
| DHL, FedEx, UPS, Aramex: prices, booking, label, tracking, pickup; a refusal, an outage and a failed sign-in told apart | `WorldwideCarriersTest`, with answers written after the descriptions, not recorded from the carriers |
| Tickets: each sees only their own and never a note; due times in working hours; one warning per step | `SupportTest`, `WorkingTimeTest` |
| Claims: limited, decided by one and paid by another, paid once | `SupportTest`, `MoneyRaceTest` |
| Order of stops never longer, windows kept, impossible ones named | `RouteOrderTest` compares with every possible order; `RouteTest` |
| Arrival times follow the work; roads or straight lines are named; one warning before it is late | `RouteTest`, with times worked out by hand |
| Proposal of riders respects area, duty, load and window, and says why | `DispatchTest`, `RouteTest` |
| Promises and their report, with a holiday and time on hold | `SlaTest`, compared with samples worked out by hand |

### Defects found by these checks and fixed

- The pages of partners showed what the company owes them with a minus sign. The ledger and the statements were right.
- Arrival times were not counted again after a delivery, only after a failed attempt.
- On a phone the stops of a run were squeezed into a narrow column.

### Not finished: needs something from outside

- **DHL, FedEx, UPS and Aramex** are written but have never spoken to the carriers. Their boxes in the checklist stay open until the test system of each has booked, labelled, tracked and cancelled a parcel. All requests were compared with the official descriptions of FedEx, UPS and Aramex, and for DHL with a client made from its description of March 2023. The form for an account says that they are untried.
- **A routing server** was tested with recorded answers in the format of OSRM, not with a running one.

### Known limits

- Without a routing server, distances are straight lines with a third added. No source knows the traffic.
- The address of a pickup has no position on the map, so ten minutes are counted for it.
- Duty rates and exchange rates are typed in. Nothing fetches them.
- The new Arabic and Urdu texts need a native reader, like the earlier ones.

## Phase 9

### How each criterion was checked

| Criterion | Evidence |
|---|---|
| A renewal is invoiced once and extends the period when paid; upgrade, downgrade, grace and return; tax | `PlatformBillingTest`, amounts worked out by hand |
| A payment that is reported several times at once counts once; a code is not used too often; credits never go below zero under parallel booking | `PlatformRaceTest` with parallel processes |
| Declined card, later attempts, refunds; a lost answer is asked for and not charged again | `CardPaymentTest` with stand-in answers. Every request was also accepted by [stripe-mock](https://github.com/stripe/stripe-mock), Stripe's own checker, which refuses a wrong field |
| Add-ons start, renew and end; plan, bought and given ones; pay per use billed once; carriers sold separately | `AddonTest` |
| Revenue, profit, costs, usage, platform tickets | `PlatformMoneyTest` |
| Neither the password, nor a reset link, nor a used code opens an account with two-factor sign-in | `TwoFactorTest` |
| Retention, export, erasure without a change of amounts, deletion of a closed company | `PrivacyTest`: compares every table before and after |
| A copy is restored into an empty database and checked; a damaged, shortened or wrongly opened one is refused | `BackupTest` with `mysqldump` and a second database, and once more on the server that CI sets up |
| Faults and slow queries without personal data; failed jobs; email once per fault | `MonitoringTest` |
| A new server with one command; a bad release goes back by itself | `deployment/test.sh`, on an empty Ubuntu 24.04 with every change |
| Tracking with 10 million shipments | See below |
| Import of merchants and customers, sample shipment | `ContactImportTest`, `SignupAndLifecycleTest`, browser test `company-life.flow` |
| Every new page on a computer and a phone, light and dark, with axe | `pages.spec` |

### Measured

Tracking a parcel with 10.1 million of them (three companies, 26 GB). The pages came from NGINX and PHP-FPM with the settings of production, on one machine with 4 cores and 15 GB that also ran the database and the visitors. Each number was asked for once, and each answer was checked for being the right parcel; none was wrong. Without the way through the internet and without HTTPS.

| Memory of MySQL | Visitors at once | Lookups | Median | 95 % within | 99 % within |
|---|---|---|---|---|---|
| 6 GB | 1 | 245 | 69 ms | 79 ms | 90 ms |
| 6 GB | 4 | 1,254 | 52 ms | 75 ms | 87 ms |
| 512 MB | 1 | 257 | 67 ms | 77 ms | 84 ms |
| 512 MB | 4 | 1,159 | 57 ms | 81 ms | 90 ms |

With little memory for MySQL, the system could still keep part of the files in its own. The limit is 100 ms. A slower processor may pass it.

Pages of staff of the company with 6.2 million parcels, once each: the list 0.2 s, search by number 0.1 s, dispatch 3 s, the dashboard 6 s at first and 0.2 s from the cache. Of 15 reports over a month, 9 took under 1 s, 5 took 2.6 to 6.6 s, and the one of merchants 10.5 s.

### Defects found by these checks and fixed

- Parallel bookings could stop each other with a deadlock on the counter of the month, when they were the first of that month. Found by the parallel test for credits.
- A release overlooked changes of the database and went into service without them. Found on the server that the tests set up.
- With millions of parcels, search by number took more than 40 seconds and the dashboard 21. Search now uses one index after the other, and failed deliveries are looked up by company and date.
- Folders on a new server belonged to the wrong user, so no backup could be written there, and an interrupted release did not find its way back to the old folder.
- The hourly billing run stopped for some companies on development machines, when several were due at once. The new page of faults showed it.
- The table of profit and loss was wider than a phone.

### Not finished: needs something from outside

- **Card payments** have never spoken to Stripe itself. The page for the account says so. A Stripe account in test mode is enough to try paying, keeping a card, charging it later and refunding.

### Known limits

- For a company with millions of parcels, the longest reports take up to 10 seconds. Searching by name reads all its parcels and was not measured.
- One nightly backup: up to a day can be lost, unless MySQL's binary logs are kept elsewhere too.
- Currencies that Stripe counts in another way (among them KWD, BHD, JOD and UGX) are paid by bank transfer only.
- Riders have no two-factor sign-in. Staff can sign a phone out.
- Rates of tax are typed in. Whether an invoice has the form that a country asks for is for a tax adviser to say.

## What is left

Everything in the brief is built. What cannot be ticked waits for accounts of other services; [ROADMAP.md](ROADMAP.md) lists them, and [PRODUCTION_READINESS.md](PRODUCTION_READINESS.md) says what to do before the platform is open to everybody.
