# Trying the outside services

One service at a time, with your own test account. The code for all of them exists; none has spoken to the real service yet. A service is ticked in [FEATURES.md](FEATURES.md) only after its steps below have worked.

| # | Service | Steps | Result |
|---|---|---|---|
| 1 | Stripe, card payments | below | Waiting for your test |
| 2 | DHL, FedEx, UPS, Aramex | written when Stripe is done | |
| 3 | Firebase, push messages | later | |
| 4 | Twilio and WhatsApp | later | |
| 5 | Shopify and Magento | later | |

Type keys only into the form of the platform. Never put them in a chat, an email or a file of the project.

## 1. Stripe

You need a free Stripe account in **test mode** (Stripe also calls it a sandbox). No real money moves. It takes about half an hour once the site runs.

### Before you start

Run the site on your computer with the demo companies, as in [INSTALLATION.md](INSTALLATION.md). All demo passwords are `demo-password-1`.

Install the [Stripe CLI](https://docs.stripe.com/stripe-cli). It brings Stripe's messages to your computer, which Stripe cannot reach by itself. Sign it in, then leave the second command running in a terminal of its own:

```bash
stripe login
```
```bash
stripe listen --events payment_intent.succeeded,payment_intent.payment_failed,refund.created,refund.updated,refund.failed --forward-to http://courier.localhost:8000/hooks/stripe
```

It prints a signing secret that begins with `whsec_`. If it cannot find `courier.localhost`, add the line `127.0.0.1 courier.localhost` to the hosts file of your computer.

On a server with a real domain you need no CLI. Add a webhook at Stripe instead, to the address that the Settings page shows, with the same five events.

### The steps

For all cards: any date in the future, any three digits, any name.

| # | Do this | It works when |
|---|---|---|
| 1 | Sign in at `http://admin.courier.localhost:8000` as `admin@example.com`. Settings, **Card payments with Stripe**: enter the secret key (`sk_test_…`) and the signing secret (`whsec_…`), press **Connect** | It says "Connected with …, in test mode" |
| 2 | In a private window, sign in at `http://karakoram.courier.localhost:8000/app` as `bilal@karakoram.example`. Open `/app/subscription/invoices`, then the open invoice of USD 90. Press **Pay by card** and use `4000 0000 0000 0002` | Stripe's page declines the card, and the invoice stays open |
| 3 | On the same page of Stripe, pay with `4242 4242 4242 4242` | You come back to "Thank you. Your payment is here.", the invoice is paid, and there is **one** payment of USD 90, not two. The CLI shows `payment_intent.succeeded` with answer 200 |
| 4 | Open Subscription | **How you pay** shows the card ending in 4242 |
| 5 | As admin: Companies, Karakoram, **Write an invoice**, for example "Test", 1, 10. As the company, open it and press **Pay with** the saved card | Paid at once, without the page of Stripe |
| 6 | As admin: Settings, set **Days to pay everything else** to 0 and save. Write another invoice of 10, then run `php artisan billing:run` | The invoice is paid by itself. This is what happens at a renewal |
| 7 | As admin: open the invoice of step 3, **Refund** USD 20 | The refund shows as done here, and Stripe's own pages show the same USD 20 |
| 8 | Write another invoice of 10. As the company, use **Pay with another card**, keep the card, and use `4000 0027 6000 3184`. Confirm when Stripe asks | Paid, and the saved card now ends in 3184 |
| 9 | Write one more invoice of 10 and run `php artisan billing:run` | It stays open, because this card wants its owner to confirm each time. The invoice says that the try failed and when the next one comes |
| 10 | As the company: Subscription, **Remove card** | The card is gone here, and from the customer at Stripe |

Set **Days to pay everything else** back to 14 afterwards.

### When a step fails

Tell which step, and what the page said. Admin, System, Faults shows errors without keys or names, so that text is safe to copy. Do not send a picture that shows a key.

When all ten work, the warning on the Settings page is taken away and the feature is ticked. Live keys come after that, with one small real payment and its refund.
