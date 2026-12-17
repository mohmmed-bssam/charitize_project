<?php

namespace App\Services;

use App\Models\Payment;
use Stripe\Checkout\Session;
use Stripe\StripeClient;

class StripeGateway
{
    private function client(): StripeClient
    {
        return new StripeClient(config('services.stripe.secret'));
    }

    /** Create a Checkout page and return its URL. */
    public function createCheckout(Payment $payment): string
    {
        return $this->client()->checkout->sessions->create([
            'payment_method_types' => ['card'],
            'mode' => 'payment',
            'line_items' => [[
                'price_data' => [
                    'currency' => 'usd',
                    'unit_amount' => (int) round($payment->amount * 100),
                    'product_data' => ['name' => 'Donation #'.$payment->id],
                ],
                'quantity' => 1,
            ]],
            'metadata' => ['payment_id' => $payment->id],
            'success_url' => route('front.donate.success').'?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => route('front.donate.cancel'),
        ])->url;
    }

    public function findSession(string $sessionId): Session
    {
        return $this->client()->checkout->sessions->retrieve($sessionId);
    }
}
