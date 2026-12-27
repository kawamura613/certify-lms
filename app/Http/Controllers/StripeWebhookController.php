<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\PaymentStatus;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use App\Services\StripeCheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class StripeWebhookController extends Controller
{
    public function handle(Request $request, StripeCheckoutService $stripe): JsonResponse
    {
        $payload = $request->getContent();
        $sigHeader = (string) $request->header('Stripe-Signature', '');

        try {
            $event = $stripe->verifyWebhookSignature($payload, $sigHeader);
        } catch (Throwable) {
            return response()->json(['error' => 'Invalid signature'], 400);
        }

        $eventId = (string) ($event->id ?? '');
        $eventType = (string) ($event->type ?? '');

        if ($eventType === 'checkout.session.completed') {
            $session = $event->data->object;
            $sessionId = (string) ($session->id ?? '');
            $paymentId = (string) ($session->metadata->payment_id ?? '');
            $paymentIntentId = isset($session->payment_intent) ? (string) $session->payment_intent : null;

            DB::transaction(function () use ($eventId, $sessionId, $paymentId, $paymentIntentId): void {
                // 同一 Stripe Event ID の重複受信を即座に無視（冪等性）
                if ($eventId !== '' && Payment::query()->where('stripe_event_id', $eventId)->exists()) {
                    return;
                }

                $payment = Payment::query()->when($paymentId !== '', fn ($q) => $q->whereKey($paymentId), fn ($q) => $q->where('stripe_checkout_session_id', $sessionId))
                    ->lockForUpdate()
                    ->first();
                if ($payment === null || $payment->status === PaymentStatus::Succeeded) {
                    return;
                }
                $payment->update([
                    'status' => PaymentStatus::Succeeded->value,
                    'stripe_checkout_session_id' => $sessionId !== '' ? $sessionId : $payment->stripe_checkout_session_id,
                    'stripe_payment_intent_id' => $paymentIntentId,
                    'stripe_event_id' => $eventId !== '' ? $eventId : null,
                    'paid_at' => now(),
                ]);
                MeetingQuotaTransaction::create([
                    'user_id' => $payment->user_id,
                    'type' => MeetingQuotaTransactionType::Purchased->value,
                    'amount' => $payment->quantity,
                    'related_payment_id' => $payment->id,
                    'note' => "追加面談パック購入（{$payment->quantity}回 / ¥".number_format($payment->amount).'）',
                    'occurred_at' => now(),
                ]);
            });
        } elseif ($eventType === 'checkout.session.expired') {
            $sessionId = (string) ($event->data->object->id ?? '');
            if ($sessionId !== '') {
                Payment::query()
                    ->where('stripe_checkout_session_id', $sessionId)
                    ->where('status', PaymentStatus::Pending->value)
                    ->update(['status' => PaymentStatus::Canceled->value]);
            }
        } elseif ($eventType === 'payment_intent.payment_failed') {
            $intentId = (string) ($event->data->object->id ?? '');
            if ($intentId !== '') {
                Payment::query()
                    ->where('stripe_payment_intent_id', $intentId)
                    ->where('status', PaymentStatus::Pending->value)
                    ->update(['status' => PaymentStatus::Failed->value]);
            }
        }

        return response()->json(['received' => true]);
    }
}
