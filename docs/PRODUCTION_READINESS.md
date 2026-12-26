# Production readiness

A review of the whole product before the first paying company, done at the end of Phase 9. For the state of one server, run `php artisan platform:check`: it lists what is missing there, and ends with an error while something necessary is.

## Verdict

The software is ready for a **pilot with a few companies** on one server. Before it is open to everybody, the points under "Before you open to the public" have to be done. They need accounts, people or decisions that are not part of the software.

## What was reviewed

| Area | State | Evidence |
|---|---|---|
| Companies cannot see each other | Ready | Scope on every model, composite foreign keys in MySQL, `TenantIsolationTest`. New tables are found by the test itself |
| Permissions | Ready | Every route of the panel must name a permission or be on a short list; `PermissionsTest` opens every page with every role |
| Sign-in | Ready | Limits on attempts, two-factor sign-in, which can be required for admins and per company; `TwoFactorTest` |
| Browser protection | Ready | Content Security Policy with a new nonce for each page, HSTS, no framing, form tokens, secure cookies per host |
| Money | Ready | Double entry, corrections by reversal, an audit that adds everything up again; races tried with parallel processes in `MoneyRaceTest` and `PlatformRaceTest` |
| Secrets | Ready | Accounts of carriers, shops, messages and Stripe are encrypted with `APP_KEY`. Faults on the System page leave out values, keys and names |
| Libraries | Ready | `composer audit` and `npm audit` run with every change and stop it when a hole is known |
| Calls to addresses that companies enter | Ready | Only public addresses, checked again when connecting |
| Backups | Ready, once a disk outside the server is set | Encrypted, restored on trial every week with a check of books and files; `BackupTest` |
| Releases | Ready | Back by themselves if the site does not answer; tried on an empty Ubuntu 24.04 with every change |
| Watching | Ready, once a monitor outside the server asks `/health` | System page, email to admins, `/health` |
| Speed | Ready for the size measured | See [PROGRESS.md](PROGRESS.md), Phase 9 |
| Privacy | Ready | Retention per company, export and erasure of a person, deletion of a closed company; `PrivacyTest` |
| Accessibility | Ready | Every page is checked with axe on a computer, light and dark, and on a phone |
| Languages | Texts complete; Arabic and Urdu not read by a native speaker | `TranslationTest` |

## Before you open to the public

| What | Why | Who |
|---|---|---|
| A penetration test by somebody else | We tested our own work. Others find what the author did not think of | Security company |
| Terms, privacy policy and a contract for processing data, for the countries you sell in | The pages exist, the texts in them are examples | Lawyer |
| Tax on your invoices | Rates per country are typed in, and the form of an invoice differs per country | Tax adviser |
| Card payments on a real Stripe account | Written after Stripe's description, never spoken to Stripe | You: an account in test mode, with the steps in [TRY_SERVICES.md](TRY_SERVICES.md) |
| DHL, FedEx, UPS, Aramex, Twilio, WhatsApp, Shopify, Magento | The same. Sell none of them before it has worked once | You: test accounts |
| Push messages and the app in both stores | Need Firebase and developer accounts; the app was tried on simulators, not on phones of riders | You |
| Email: SPF, DKIM and DMARC for your domain | Otherwise invitations and codes end up as spam | Whoever runs your DNS |
| Arabic and Urdu read once by a native speaker | | Translator |
| A restore done by the person who will have to do it | A written procedure is no practice | Your operator |

## Limits to know

- **One server is one point of failure.** If it stops, all companies stop. [DEPLOYMENT.md](DEPLOYMENT.md), section 7, says how to add more; that has not been tried with real load.
- **Up to a day of work can be lost** with the disk of the server, unless MySQL's binary logs are kept elsewhere as well.
- The database does not go back with a release. Changes to it have to work with the version before.
- Faults are found on the server itself. There is no trace of one request through several services, because there is only one.
- Searching a person by telephone number for an export reads all shipments of that company. With millions of them this takes a while.
