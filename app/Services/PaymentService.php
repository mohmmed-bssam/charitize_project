<?php

namespace App\Services;

use App\Models\Cause;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\NewDonation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

class PaymentService
{
    /**
     * Record a payment that the gateway has confirmed as paid.
     *
     * Safe to call more than once for the same payment: the success page and
     * the webhook can both arrive, in any order, and only the first one counts.
     */
    public function confirm(int $paymentId, ?string $transactionNumber): Payment
    {
        [$payment, $justConfirmed] = DB::transaction(function () use ($paymentId, $transactionNumber) {
            // Every confirmation locks the cause first, so two donations to the
            // same cause cannot both read an old total.
            $causeId = Payment::findOrFail($paymentId)->cause_id;
            $cause = Cause::lockForUpdate()->find($causeId);
            $payment = Payment::lockForUpdate()->findOrFail($paymentId);

            if ($payment->status === 'completed') {
                return [$payment, false];
            }

            $payment->update([
                'status' => 'completed',
                'transaction_number' => $transactionNumber,
            ]);

            if ($cause && $cause->donations()->completed()->sum('amount') >= $cause->goal) {
                $cause->update(['status' => 'close']);
            }

            return [$payment, true];
        });

        if ($justConfirmed) {
            $this->notifyAdmins($payment);
        }

        return $payment;
    }

    /** Cancel a payment that was never paid. A completed payment is left alone. */
    public function cancel(int $paymentId): void
    {
        Payment::whereKey($paymentId)
            ->where('status', 'processing')
            ->update(['status' => 'canceled']);
    }

    private function notifyAdmins(Payment $payment): void
    {
        // The money is already recorded, so a mail error must not fail the request.
        try {
            if ($payment->case->exists) {
                Notification::send(
                    User::where('type', 'admin')->get(),
                    new NewDonation($payment, $payment->case)
                );
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
