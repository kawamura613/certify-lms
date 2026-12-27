<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeClient;
use Stripe\Webhook;
use UnexpectedValueException;

class StripeCheckoutService
{
    public function isConfigured(): bool
    {
        return ! empty(config('services.stripe.secret'));
    }

    /**
     * @return array{id: string, url: string}
     */
    public function createCheckoutSession(Payment $payment, MeetingPack $pack, User $user): array
    {
        $client = new StripeClient((string) config('services.stripe.secret'));

        $session = $client->checkout->sessions->create([
            'mode' => 'payment',
            'customer_email' => $user->email,
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => 'jpy',
                    'unit_amount' => $pack->price,
                    'product_data' => [
                        'name' => $pack->name,
                        'description' => "追加面談 {$pack->meeting_count} 回パック",
                    ],
                ],
            ]],
            'metadata' => [
                'payment_id' => $payment->id,
                'user_id' => $user->id,
                'meeting_pack_id' => $pack->id,
            ],
            'success_url' => route('meeting-quota.success').'?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => route('meeting-quota.checkout'),
        ]);

        return [
            'id' => (string) $session->id,
            'url' => (string) $session->url,
        ];
    }

    /**
     * @throws UnexpectedValueException
     * @throws SignatureVerificationException
     */
    public function verifyWebhookSignature(string $payload, string $sigHeader): Event
    {
        return Webhook::constructEvent(
            $payload,
            $sigHeader,
            (string) config('services.stripe.webhook_secret'),
        );
    }
}
