# Courier management platform

A multi-tenant SaaS for courier companies: each company gets its own address, brand, team and roles, and its data is kept apart from every other company's. Built with Laravel 13, MySQL 8, Redis and Bootstrap 5.

**Status: all nine phases are built.** Some connections still have to be tried with real accounts of the services behind them, before you sell them.

| Part | What is in it |
|---|---|
| Platform | Companies, plans and limits, invoices with tax, add-ons, coupons, shipment credits, pay per use, revenue and profit, support tickets, backups, faults and speed |
| Courier company | Branches, staff and roles, merchants, rates, booking, labels, dispatch, hubs, returns, cash on delivery, settlements, invoices, double-entry accounts, franchises, customs, tickets and claims, routes, promises, reports |
| Website and portals | A website per company with a page builder, own domain and three languages; online booking; customer accounts; a merchant portal |
| Riders | An app for Android and iOS that works without a connection, and pages for the browser |
| Connections | REST API, webhooks, email, WooCommerce, OpenCart and own websites. **Written, but waiting for an account to try them with:** SMS, WhatsApp, push, Shopify, Magento, DHL, FedEx, UPS, Aramex, card payments through Stripe |

See [progress](docs/PROGRESS.md) for how each part was checked.

| Document | What it holds |
|---|---|
| [Installation](docs/INSTALLATION.md) | Run it on your machine, demo accounts, tests |
| [Trying the outside services](docs/TRY_SERVICES.md) | Test each connection with your own account, one at a time, beginning with Stripe |
| [Deployment](docs/DEPLOYMENT.md) | A new server in one command, DNS, TLS, releases, backups, restore |
| [Production readiness](docs/PRODUCTION_READINESS.md) | What was reviewed, and what is left before you open to the public |
| [Architecture](docs/ARCHITECTURE.md) | How it is built, how tenants are kept apart, decisions |
| [Modules and workflows](docs/MODULES.md) | What each part does, and how shipments and money move |
| [Database](docs/DATABASE.md) | Every table and relationship |
| [Roadmap](docs/ROADMAP.md) | Phases, acceptance criteria, what the product owner must supply |
| [Feature checklist](docs/FEATURES.md) | All 599 requested features with phase and state |
| [Progress](docs/PROGRESS.md) | What is done, how it was checked, known limits |
