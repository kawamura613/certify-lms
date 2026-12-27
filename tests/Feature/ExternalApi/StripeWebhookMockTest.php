<?php

declare(strict_types=1);

namespace Tests\Feature\ExternalApi;

use App\Enums\MeetingPackStatus;
use App\Enums\PaymentStatus;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use App\Services\MeetingQuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('external-api')]
class StripeWebhookMockTest extends TestCase
{
    use RefreshDatabase;

    private function buildStripeSignatureHeader(string $payload, string $secret, ?int $timestamp = null): string
    {
        $ts = $timestamp ?? time();
        $signedPayload = "{$ts}.{$payload}";
        $signature = hash_hmac('sha256', $signedPayload, $secret);

        return "t={$ts},v1={$signature}";
    }

    public function test_real_hmac_signature_verification_idempotency_and_unexpected_events(): void
    {
        $secret = 'whsec_test_secret_key_for_hmac_verification';
        config(['services.stripe.webhook_secret' => $secret]);
        $admin = User::factory()->admin()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 0]);
        $pack = MeetingPack::create([
            'name' => '追加面談 4 回パック',
            'meeting_count' => 4,
            'price' => 12000,
            'status' => MeetingPackStatus::Published->value,
            'sort_order' => 1,
            'created_by_user_id' => $admin->id,
            'updated_by_user_id' => $admin->id,
        ]);
        $payment = Payment::create([
            'user_id' => $student->id,
            'meeting_pack_id' => $pack->id,
            'quantity' => 4,
            'amount' => 12000,
            'currency' => 'jpy',
            'status' => PaymentStatus::Pending->value,
            'stripe_checkout_session_id' => 'cs_hmac_001',
        ]);
        $payload = json_encode([
            'id' => 'evt_hmac_unique_001',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_hmac_001',
                    'object' => 'checkout.session',
                    'payment_intent' => 'pi_hmac_001',
                    'metadata' => [
                        'payment_id' => $payment->id,
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        // 1. 署名ヘッダ欠落 → 400 拒否
        $this->call('POST', '/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertStatus(400);
        // 2. 不正な署名 → 400 拒否
        $badSig = $this->buildStripeSignatureHeader($payload, 'wrong_secret');
        $this->call('POST', '/webhooks/stripe', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => $badSig,
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertStatus(400);
        $this->assertSame(0, app(MeetingQuotaService::class)->remaining($student));
        // 3. 正規 HMAC 署名で 1 回目送信 → 残数 +4 加算
        $validSig = $this->buildStripeSignatureHeader($payload, $secret);
        $this->call('POST', '/webhooks/stripe', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => $validSig,
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertOk();
        $this->assertSame(PaymentStatus::Succeeded, $payment->fresh()->status);
        $this->assertSame(4, app(MeetingQuotaService::class)->remaining($student));
        $this->assertDatabaseCount('meeting_quota_transactions', 1);
        // 4. 同じ通知が二重配信されても残数は 4 のまま（冪等性）
        $this->call('POST', '/webhooks/stripe', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => $validSig,
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertOk();
        $this->assertSame(4, app(MeetingQuotaService::class)->remaining($student));
        $this->assertDatabaseCount('meeting_quota_transactions', 1);
        // 5. 想定外のイベントタイプでも破綻せず 200 を返す
        $unknownPayload = json_encode([
            'id' => 'evt_hmac_unknown_002',
            'object' => 'event',
            'type' => 'customer.subscription.updated',
            'data' => ['object' => ['id' => 'sub_123']],
        ], JSON_THROW_ON_ERROR);
        $unknownSig = $this->buildStripeSignatureHeader($unknownPayload, $secret);
        $this->call('POST', '/webhooks/stripe', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => $unknownSig,
            'CONTENT_TYPE' => 'application/json',
        ], $unknownPayload)->assertOk();
    }
}
