<?php

namespace App\Services;

use App\Models\Payment;
use PayPalCheckoutSdk\Core\PayPalHttpClient;
use PayPalCheckoutSdk\Orders\OrdersCaptureRequest;
use PayPalCheckoutSdk\Orders\OrdersCreateRequest;
use PayPalCheckoutSdk\Orders\OrdersGetRequest;
use PayPalHttp\HttpException;
use RuntimeException;

class PayPalGateway
{
    public function __construct(private PayPalHttpClient $client) {}

    /** @return array{id: string, url: string} */
    public function createOrder(Payment $payment): array
    {
        $request = new OrdersCreateRequest();
        $request->prefer('return=representation');
        $request->body = [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => (string) $payment->id,
                'amount' => [
                    'value' => number_format($payment->amount, 2, '.', ''),
                    'currency_code' => 'USD',
                ],
            ]],
            'application_context' => [
                'return_url' => route('front.donate.paypal.success'),
                'cancel_url' => route('front.donate.cancel'),
            ],
        ];

        $order = $this->client->execute($request)->result;

        foreach ($order->links as $link) {
            if ($link->rel === 'approve') {
                return ['id' => $order->id, 'url' => $link->href];
            }
        }

        throw new RuntimeException('No approval link found in PayPal response');
    }

    /** Take the approved money. Returns true only when PayPal says it is paid. */
    public function capture(string $orderId): bool
    {
        try {
            $request = new OrdersCaptureRequest($orderId);
            $request->prefer('return=representation');
            $order = $this->client->execute($request)->result;
        } catch (HttpException $e) {
            // Already captured (for example the donor refreshed the page):
            // ask PayPal for the order instead of failing.
            if (! str_contains($e->getMessage(), 'ORDER_ALREADY_CAPTURED')) {
                throw $e;
            }
            $order = $this->client->execute(new OrdersGetRequest($orderId))->result;
        }

        $capture = $order->purchase_units[0]->payments->captures[0] ?? null;

        return $capture?->status === 'COMPLETED';
    }
}
