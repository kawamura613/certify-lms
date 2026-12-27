<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\MeetingPackStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserStatus;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Services\StripeCheckoutService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

class MeetingQuotaCheckoutController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()?->status === UserStatus::InProgress, 403);

        $plans = MeetingPack::query()
            ->published()
            ->ordered()
            ->get();

        return view('meeting-quota.checkout-select', [
            'plans' => $plans,
        ]);
    }

    public function store(Request $request, StripeCheckoutService $stripe): RedirectResponse
    {
        abort_unless($request->user()?->status === UserStatus::InProgress, 403);

        $validated = $request->validate([
            'meeting_pack_id' => ['required', 'string'],
        ]);

        $pack = MeetingPack::query()
            ->whereKey($validated['meeting_pack_id'])
            ->where('status', MeetingPackStatus::Published->value)
            ->first();

        abort_if($pack === null, 404);

        if (! $stripe->isConfigured()) {
            return redirect()
                ->route('meeting-quota.checkout')
                ->with('error', '現在決済サービスの準備中のため購入できません。管理者にお問い合わせください。');
        }

        $user = $request->user();

        $payment = Payment::create([
            'user_id' => $user->id,
            'meeting_pack_id' => $pack->id,
            'quantity' => $pack->meeting_count,
            'amount' => $pack->price,
            'currency' => 'jpy',
            'status' => PaymentStatus::Pending->value,
        ]);

        try {
            $session = $stripe->createCheckoutSession($payment, $pack, $user);
            $payment->update([
                'stripe_checkout_session_id' => $session['id'],
            ]);

            return redirect()->away($session['url']);
        } catch (Throwable) {
            $payment->update(['status' => PaymentStatus::Failed->value]);

            return redirect()
                ->route('meeting-quota.checkout')
                ->with('error', '決済画面の起動に失敗しました。時間をおいて再度お試しください。');
        }
    }

    public function success(Request $request): View
    {
        abort_unless($request->user()?->status === UserStatus::InProgress, 403);

        $user = $request->user();
        $sessionId = $request->string('session_id')->toString();

        $payment = null;
        if ($sessionId !== '') {
            $payment = Payment::query()
                ->with('meetingPack')
                ->where('user_id', $user->id)
                ->where('stripe_checkout_session_id', $sessionId)
                ->first();
        }

        if ($payment === null) {
            $payment = Payment::query()
                ->with('meetingPack')
                ->where('user_id', $user->id)
                ->latest()
                ->first();
        }

        return view('meeting-quota.success', [
            'payment' => $payment,
        ]);
    }
}
