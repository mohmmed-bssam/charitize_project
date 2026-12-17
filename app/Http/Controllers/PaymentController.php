<?php

namespace App\Http\Controllers;

use App\Models\Cause;
use App\Models\Payment;
use App\Services\PaymentService;
use App\Services\PayPalGateway;
use App\Services\StripeGateway;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;

class PaymentController extends Controller
{
    public function __construct(
        private PaymentService $payments,
        private StripeGateway $stripe,
    ) {}

    public function donate(Cause $cause)
    {
        return view('front.donate', [
            'case' => $cause,
        ]);
    }

    public function donate_process(Request $request)
    {
        $data = $request->validate([
            'case_id' => 'required|integer',
            'custom_amount' => 'nullable|numeric|decimal:0,2|min:1|max:100000',
            'fixed_amount' => 'required_without:custom_amount|numeric|in:10,20,30,40,50',
            'payment_gateway' => 'required|in:stripe,paypal',
        ]);

        $case = Cause::where('status', 'open')->findOrFail($data['case_id']);

        // The donation stays "processing" until the gateway confirms the money.
        $payment = Payment::create([
            'cause_id' => $case->id,
            'user_id' => $request->boolean('anonymous') ? null : Auth::id(),
            'amount' => $data['custom_amount'] ?? $data['fixed_amount'],
            'payment_gateway' => $data['payment_gateway'],
        ]);

        try {
            return redirect()->away(match ($data['payment_gateway']) {
                'stripe' => $this->stripe->createCheckout($payment),
                'paypal' => $this->startPaypal($payment),
            });
        } catch (Throwable $e) {
            report($e);
            $this->payments->cancel($payment->id);

            return redirect()->route('front.donate', $case)
                ->withErrors('We could not start the payment. Please try again.');
        }
    }

    /** The donor comes back from Stripe. */
    public function donate_success(Request $request)
    {
        $sessionId = $request->query('session_id');
        abort_unless(is_string($sessionId) && $sessionId !== '', 404);

        $session = $this->stripe->findSession($sessionId);
        abort_if($session->payment_status !== 'paid', 400, 'Payment not completed');

        $paymentId = $session->metadata->payment_id ?? null;
        abort_unless($paymentId, 404);

        $payment = $this->payments->confirm((int) $paymentId, $session->payment_intent);

        return view('front.payment.success', ['payment' => $payment]);
    }

    /** The donor approved the order at PayPal; the money is taken here. */
    public function paypal_success(Request $request)
    {
        $payment = $this->findPaypalPayment($request);
        abort_unless($payment, 404);

        if ($payment->status !== 'completed') {
            $paid = app(PayPalGateway::class)->capture($payment->transaction_number);
            abort_unless($paid, 400, 'Payment not completed');

            $payment = $this->payments->confirm($payment->id, $payment->transaction_number);
        }

        return view('front.payment.success', ['payment' => $payment]);
    }

    public function donate_cancel(Request $request)
    {
        // PayPal sends the order id back. For Stripe, the webhook cancels the
        // payment when the checkout page expires.
        if ($payment = $this->findPaypalPayment($request)) {
            $this->payments->cancel($payment->id);
        }

        return view('front.payment.cancel');
    }

    private function startPaypal(Payment $payment): string
    {
        $order = app(PayPalGateway::class)->createOrder($payment);

        // Saved now so the donor's return can be matched to this payment.
        $payment->update(['transaction_number' => $order['id']]);

        return $order['url'];
    }

    private function findPaypalPayment(Request $request): ?Payment
    {
        $orderId = $request->query('token');

        if (! is_string($orderId) || $orderId === '') {
            return null;
        }

        return Payment::where('payment_gateway', 'paypal')
            ->where('transaction_number', $orderId)
            ->first();
    }
}
