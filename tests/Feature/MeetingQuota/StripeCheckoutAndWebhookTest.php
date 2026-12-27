<?php

declare(strict_types=1);

namespace Tests\Feature\MeetingQuota;

use App\Enums\MeetingPackStatus;
use App\Enums\PaymentStatus;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use App\Services\MeetingQuotaService;
use App\Services\StripeCheckoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Stripe\Event;
use Tests\TestCase;
use UnexpectedValueException;

class StripeCheckoutAndWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_access_control_only_in_progress_student_can_access_checkout(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $graduated = User::factory()->student()->graduated()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $admin = User::factory()->admin()->inProgress()->create();

        $this->actingAs($student)->get(route('meeting-quota.checkout'))->assertOk();
        $this->actingAs($graduated)->get(route('meeting-quota.checkout'))->assertForbidden();
        $this->actingAs($coach)->get(route('meeting-quota.checkout'))->assertForbidden();
        $this->actingAs($admin)->get(route('meeting-quota.checkout'))->assertForbidden();
    }

    public function test_student_can_only_checkout_published_meeting_pack(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();

        $publishedPack = MeetingPack::create([
            'name' => '追加面談 3 回パック',
            'description' => '集中サポート',
            'meeting_count' => 3,
            'price' => 9800,
            'status' => MeetingPackStatus::Published->value,
            'sort_order' => 1,
            'created_by_user_id' => $admin->id,
            'updated_by_user_id' => $admin->id,
        ]);

        $draftPack = MeetingPack::create([
            'name' => '非公開パック',
            'meeting_count' => 5,
            'price' => 15000,
            'status' => MeetingPackStatus::Draft->value,
            'sort_order' => 2,
            'created_by_user_id' => $admin->id,
            'updated_by_user_id' => $admin->id,
        ]);

        // 非公開パックは直叩きでも 404
        $this->actingAs($student)
            ->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $draftPack->id])
            ->assertNotFound();

        $mock = Mockery::mock(StripeCheckoutService::class);
        $mock->shouldReceive('isConfigured')->andReturn(true);
        $mock->shouldReceive('createCheckoutSession')
            ->once()
            ->andReturn([
                'id' => 'cs_test_12345',
                'url' => 'https://stripe.com',
            ]);
        $this->app->instance(StripeCheckoutService::class, $mock);

        $res = $this->actingAs($student)
            ->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $publishedPack->id]);

        $res->assertRedirect('https://stripe.com');

        $this->assertDatabaseHas('payments', [
            'user_id' => $student->id,
            'meeting_pack_id' => $publishedPack->id,
            'quantity' => 3,
            'amount' => 9800,
            'status' => PaymentStatus::Pending->value,
            'stripe_checkout_session_id' => 'cs_test_12345',
        ]);
    }

    public function test_webhook_verifies_signature_adds_quota_once_and_is_idempotent(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 1]);
        $pack = MeetingPack::create([
            'name' => '追加面談 2 回パック',
            'meeting_count' => 2,
            'price' => 6000,
            'status' => MeetingPackStatus::Published->value,
            'sort_order' => 1,
            'created_by_user_id' => $admin->id,
            'updated_by_user_id' => $admin->id,
        ]);

        $payment = Payment::create([
            'user_id' => $student->id,
            'meeting_pack_id' => $pack->id,
            'quantity' => 2,
            'amount' => 6000,
            'currency' => 'jpy',
            'status' => PaymentStatus::Pending->value,
            'stripe_checkout_session_id' => 'cs_test_abc',
        ]);

        $event = Event::constructFrom([
            'id' => 'evt_test_unique_001',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_abc',
                    'payment_intent' => 'pi_test_999',
                    'metadata' => [
                        'payment_id' => $payment->id,
                    ],
                ],
            ],
        ]);

        $mock = Mockery::mock(StripeCheckoutService::class);
        $mock->shouldReceive('verifyWebhookSignature')
            ->with('invalid-payload', 'bad-sig')
            ->once()
            ->andThrow(new UnexpectedValueException('Invalid signature'));
        $mock->shouldReceive('verifyWebhookSignature')
            ->with('valid-payload', 'valid-sig')
            ->twice()
            ->andReturn($event);
        $this->app->instance(StripeCheckoutService::class, $mock);

        // 1. 署名不正は 400 で拒否
        $this->call('POST', '/webhooks/stripe', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => 'bad-sig',
            'CONTENT_TYPE' => 'application/json',
        ], 'invalid-payload')->assertStatus(400);

        $this->assertSame(1, app(MeetingQuotaService::class)->remaining($student));

        // 2. 正規 Webhook 1 回目 → 残数が +2 され合計 3 回になる
        $this->call('POST', '/webhooks/stripe', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => 'valid-sig',
            'CONTENT_TYPE' => 'application/json',
        ], 'valid-payload')->assertOk();

        $this->assertSame(PaymentStatus::Succeeded, $payment->fresh()->status);
        $this->assertSame(3, app(MeetingQuotaService::class)->remaining($student));
        $this->assertDatabaseCount('meeting_quota_transactions', 1);

        // 3. 同じ Webhook イベントの重複再送 → 200 を返すが二重加算されない
        $this->call('POST', '/webhooks/stripe', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => 'valid-sig',
            'CONTENT_TYPE' => 'application/json',
        ], 'valid-payload')->assertOk();

        $this->assertSame(3, app(MeetingQuotaService::class)->remaining($student));
        $this->assertDatabaseCount('meeting_quota_transactions', 1);
    }

    public function test_success_page_displays_payment_summary(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $payment = Payment::create([
            'user_id' => $student->id,
            'quantity' => 3,
            'amount' => 9800,
            'currency' => 'jpy', 'status' => PaymentStatus::Succeeded->value,
            'stripe_checkout_session_id' => 'cs_success_001',
            'paid_at' => now(),
        ]);
        $this->actingAs($student)
            ->get(route('meeting-quota.success', ['session_id' => 'cs_success_001']))
            ->assertOk()
            ->assertSee('お支払いが完了しました')
            ->assertSee('9,800');
    }
}
