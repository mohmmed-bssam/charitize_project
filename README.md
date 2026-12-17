# Charitize

A donation website built with Laravel 12. Visitors choose a cause and donate by card (Stripe) or PayPal. Admins manage the content from a dashboard.

## Features

- Public site with causes, events, services, team and testimonials
- Donations through Stripe Checkout and PayPal, with an anonymous option
- Admin dashboard for causes, categories, sliders, events, donors and donations
- English and Arabic
- Admin notification for each confirmed donation

## How payments work

1. A donation is saved as `processing`, then the donor goes to Stripe or PayPal.
2. It becomes `completed` only after the gateway confirms the money.
   - **Stripe:** by the signed webhook, or by the success page, whichever comes first.
   - **PayPal:** when the donor returns and the order is captured.
3. Saving the payment and checking the cause's goal happen in one database transaction, with the cause locked.
4. Confirming the same payment twice has no extra effect.
5. If saving fails, the webhook answers with a 500 so Stripe sends it again.

The code is in `app/Services`, `PaymentController` and `StripeWebhookController`.

## Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
npm install && npm run build
php artisan serve
```

The home and about pages read their text and logo from the settings table, so sign in as an admin (`type` = `admin` in the `users` table) and fill in **Settings** first.

Add your test keys to `.env`:

```
STRIPE_SECRET=
STRIPE_WEBHOOK_SECRET=
PAYPAL_CLIENT_ID=
PAYPAL_CLIENT_SECRET=
PAYPAL_MODE=sandbox
```

To receive Stripe webhooks locally:

```bash
stripe listen --forward-to localhost:8000/stripe/webhook
```

In production, add `https://your-domain/stripe/webhook` in Stripe for `checkout.session.completed` and `checkout.session.expired`.

## Tests

```bash
php artisan test tests/Feature/DonationTest.php
```
