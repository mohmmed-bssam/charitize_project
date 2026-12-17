<?php

use App\Models\Category;
use App\Models\Cause;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\NewDonation;
use App\Services\PaymentService;
use App\Services\PayPalGateway;
use App\Services\StripeGateway;
use Illuminate\Support\Facades\Notification;
use Stripe\Checkout\Session;

beforeEach(function () {
    config(['services.stripe.webhook_secret' => 'test-webhook-secret']);
    Notification::fake();

    $this->admin = User::factory()->create();
    $this->admin->forceFill(['type' => 'admin'])->save();

    $category = Category::create(['title' => ['en' => 'Food', 'ar' => 'غذاء']]);
    $this->cause = Cause::create([
        'title' => ['en' => 'Meals', 'ar' => 'وجبات'],
        'content' => ['en' => 'Text', 'ar' => 'نص'],
        'goal' => 100,
        'category_id' => $category->id,
    ]);
});

function pendingPayment(Cause $cause, float $amount = 20, array $extra = []): Payment
{
    return Payment::create([
        'cause_id' => $cause->id,
        'amount' => $amount,
        'payment_gateway' => 'stripe',
        ...$extra,
    ])->refresh();
}

function sendWebhook($test, string $type, array $session, string $secret = 'test-webhook-secret')
{
    $body = json_encode([
        'id' => 'evt_1',
        'object' => 'event',
        'type' => $type,
        'data' => ['object' => ['id' => 'cs_1', 'object' => 'checkout.session', ...$session]],
    ]);
    $time = time();
    $signature = hash_hmac('sha256', "$time.$body", $secret);

    return $test->call('POST', '/stripe/webhook', [], [], [], [
        'HTTP_STRIPE_SIGNATURE' => "t=$time,v1=$signature",
        'CONTENT_TYPE' => 'application/json',
    ], $body);
}

function paidSession(Payment $payment): array
{
    return [
        'payment_status' => 'paid',
        'payment_intent' => 'pi_1',
        'metadata' => ['payment_id' => (string) $payment->id],
    ];
}

it('does not count a donation or close the cause before it is paid', function () {
    $this->mock(StripeGateway::class)->shouldReceive('createCheckout')->andReturn('https://checkout.test/1');

    $this->post(route('front.donate.process'), [
        'case_id' => $this->cause->id,
        'custom_amount' => '5000',
        'payment_gateway' => 'stripe',
    ])->assertRedirect('https://checkout.test/1');

    expect(Payment::sole()->status)->toBe('processing')
        ->and($this->cause->fresh()->status)->toBe('open')
        ->and($this->cause->fresh()->raised)->toEqual(0);
    Notification::assertNothingSent();
});

it('records a paid donation from the webhook once, even if sent twice', function () {
    $payment = pendingPayment($this->cause);

    sendWebhook($this, 'checkout.session.completed', paidSession($payment))->assertOk();
    sendWebhook($this, 'checkout.session.completed', paidSession($payment))->assertOk();

    expect($payment->fresh()->status)->toBe('completed')
        ->and($payment->fresh()->transaction_number)->toBe('pi_1')
        ->and($this->cause->fresh()->raised)->toEqual(20);
    Notification::assertSentToTimes($this->admin, NewDonation::class, 1);
});

it('closes the cause when confirmed donations reach the goal', function () {
    pendingPayment($this->cause, 500);
    $first = pendingPayment($this->cause, 60);
    $second = pendingPayment($this->cause, 40);

    sendWebhook($this, 'checkout.session.completed', paidSession($first))->assertOk();
    expect($this->cause->fresh()->status)->toBe('open');

    sendWebhook($this, 'checkout.session.completed', paidSession($second))->assertOk();
    expect($this->cause->fresh()->status)->toBe('close');
});

it('rejects a webhook with a wrong signature', function () {
    $payment = pendingPayment($this->cause);

    sendWebhook($this, 'checkout.session.completed', paidSession($payment), 'wrong')->assertStatus(400);

    expect($payment->fresh()->status)->toBe('processing');
});

it('does not complete an unpaid session', function () {
    $payment = pendingPayment($this->cause);

    sendWebhook($this, 'checkout.session.completed', [...paidSession($payment), 'payment_status' => 'unpaid'])->assertOk();

    expect($payment->fresh()->status)->toBe('processing');
});

it('cancels an expired checkout but never a completed donation', function () {
    $payment = pendingPayment($this->cause);
    $completed = pendingPayment($this->cause, 20, ['status' => 'completed']);

    sendWebhook($this, 'checkout.session.expired', [...paidSession($payment), 'payment_status' => 'unpaid'])->assertOk();
    sendWebhook($this, 'checkout.session.expired', [...paidSession($completed), 'payment_status' => 'unpaid'])->assertOk();

    expect($payment->fresh()->status)->toBe('canceled')
        ->and($completed->fresh()->status)->toBe('completed');
});

it('answers 500 when saving fails so Stripe retries', function () {
    $payment = pendingPayment($this->cause);
    $this->mock(PaymentService::class)->shouldReceive('confirm')->andThrow(new RuntimeException('database down'));

    sendWebhook($this, 'checkout.session.completed', paidSession($payment))->assertStatus(500);
});

it('shows the success page after a Stripe payment', function () {
    $payment = pendingPayment($this->cause);
    $this->mock(StripeGateway::class)->shouldReceive('findSession')->with('cs_1')
        ->andReturn(Session::constructFrom(['id' => 'cs_1', ...paidSession($payment)]));

    $this->get(route('front.donate.success', ['session_id' => 'cs_1']))->assertOk()->assertSee('$20');

    expect($payment->fresh()->status)->toBe('completed');
});

it('sends a PayPal donor to PayPal and takes the money on return', function () {
    $paypal = $this->mock(PayPalGateway::class);
    $paypal->shouldReceive('createOrder')->andReturn(['id' => 'ORDER1', 'url' => 'https://paypal.test/1']);
    $paypal->shouldReceive('capture')->once()->with('ORDER1')->andReturn(true);

    $this->post(route('front.donate.process'), [
        'case_id' => $this->cause->id,
        'fixed_amount' => '20',
        'payment_gateway' => 'paypal',
    ])->assertRedirect('https://paypal.test/1');

    expect(Payment::sole()->status)->toBe('processing');

    // Refreshing the page must not capture again.
    $this->get(route('front.donate.paypal.success', ['token' => 'ORDER1']))->assertOk();
    $this->get(route('front.donate.paypal.success', ['token' => 'ORDER1']))->assertOk();

    expect(Payment::sole()->status)->toBe('completed');
});

it('does not complete a PayPal payment that was not captured', function () {
    $payment = pendingPayment($this->cause, 20, ['payment_gateway' => 'paypal', 'transaction_number' => 'ORDER1']);
    $this->mock(PayPalGateway::class)->shouldReceive('capture')->andReturn(false);

    $this->get(route('front.donate.paypal.success', ['token' => 'ORDER1']))->assertStatus(400);

    expect($payment->fresh()->status)->toBe('processing');
});

it('shows the cancel page and cancels the PayPal payment', function () {
    $payment = pendingPayment($this->cause, 20, ['payment_gateway' => 'paypal', 'transaction_number' => 'ORDER1']);

    $this->get(route('front.donate.cancel', ['token' => 'ORDER1']))->assertOk();
    $this->get(route('front.donate.cancel'))->assertOk();

    expect($payment->fresh()->status)->toBe('canceled');
});

it('rejects bad amounts and closed causes', function () {
    $form = ['case_id' => $this->cause->id, 'payment_gateway' => 'stripe'];

    $this->post(route('front.donate.process'), [...$form, 'custom_amount' => '-5'])->assertSessionHasErrors('custom_amount');
    $this->post(route('front.donate.process'), $form)->assertSessionHasErrors('fixed_amount');

    $this->cause->update(['status' => 'close']);
    $this->post(route('front.donate.process'), [...$form, 'fixed_amount' => '20'])->assertNotFound();

    expect(Payment::count())->toBe(0);
});
