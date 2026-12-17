<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Services\PaymentService;
use Illuminate\Http\Request;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use UnexpectedValueException;

class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, PaymentService $payments)
    {
        $secret = config('services.stripe.webhook_secret');
        abort_if(blank($secret), 500, 'Stripe webhook secret is not configured');

        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                (string) $request->header('Stripe-Signature'),
                $secret
            );
        } catch (UnexpectedValueException|SignatureVerificationException) {
            abort(400, 'Invalid webhook');
        }

        if (! str_starts_with($event->type, 'checkout.session.')) {
            return response('ignored');
        }

        $session = $event->data->object;
        $paymentId = $session->metadata->payment_id ?? null;

        // The same Stripe account may serve other sites.
        if (! $paymentId || ! Payment::whereKey($paymentId)->exists()) {
            return response('ignored');
        }

        // A database error here is not caught on purpose: Laravel answers 500
        // and Stripe sends the event again later.
        if ($event->type === 'checkout.session.expired') {
            $payments->cancel((int) $paymentId);
        } elseif ($session->payment_status === 'paid') {
            $payments->confirm((int) $paymentId, $session->payment_intent);
        }

        return response('ok');
    }
}
