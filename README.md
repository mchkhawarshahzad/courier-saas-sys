# Courier management platform

A multi-tenant SaaS for courier companies: each company gets its own address, brand, team and roles, and its data is kept apart from every other company's. Built with Laravel 13, MySQL 8, Redis and Bootstrap 5.

**Status: Phases 1 to 7 of 9 are built.** They cover tenancy, sign-in, roles, the platform admin panel, sign-up, plans and limits; branches, merchants, rates, booking, labels, the shipment workflow, file import, public tracking and reports; a website for each company with a page builder, own domains, three languages, online booking, customer accounts and a merchant portal; and riders with their own phone pages, dispatch, proof of delivery, bags, manifests, trips, returns and a live map; and price lists with versions, cash on delivery from the door to the merchant's bank account, invoices, prepaid balances, double-entry accounts and financial reports. The rider app for Android and iOS works without a connection and records every action once; push messages and the camera still need a test with a Firebase project and real phones. A REST API, webhooks, notifications by email, SMS, WhatsApp, push and in the panel, and connections to WooCommerce, OpenCart, Shopify, Magento and own websites are in place; SMS, WhatsApp, Shopify and Magento still need accounts to be tried with. See [progress](docs/PROGRESS.md) and the [roadmap](docs/ROADMAP.md).

| Document | What it holds |
|---|---|
| [Installation](docs/INSTALLATION.md) | Run it on your machine, demo accounts, tests |
| [Deployment](docs/DEPLOYMENT.md) | Servers, DNS, TLS, workers, releases, backups |
| [Architecture](docs/ARCHITECTURE.md) | How it is built, how tenants are kept apart, decisions |
| [Modules and workflows](docs/MODULES.md) | What each part does, and how shipments and money move |
| [Database](docs/DATABASE.md) | Every table and relationship |
| [Roadmap](docs/ROADMAP.md) | Phases, acceptance criteria, what the product owner must supply |
| [Feature checklist](docs/FEATURES.md) | All 597 requested features with phase and state |
| [Progress](docs/PROGRESS.md) | What is done, how it was checked, known limits |
