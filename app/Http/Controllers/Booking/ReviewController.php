<?php

namespace App\Http\Controllers\Booking;

use App\Http\Requests\Booking\ReviewRequest;
use App\Queries\BookingEntryRead;
use App\Queries\CustomerBookingReceipt;
use App\Services\BookingService;
use App\Support\Application\CustomerBooking\BookingTransport;
use App\Support\Application\CustomerBooking\EntryIntent;
use App\Support\Application\CustomerBooking\PricePreview;
use App\Support\Services\ApplicationError;
use App\Support\Services\ExactNumbers;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final readonly class ReviewController
{
    public function __construct(private EntryIntent $intents, private BookingTransport $transport, private BookingEntryRead $read) {}

    /** @return array<string,mixed> */
    private function draft(Request $r, string $id): array
    {
        $d = $this->intents->get($r, $id, $r->is('member/*') ? 'member' : 'guest');
        $this->transport->authorize($r, $d);

        return $d;
    }

    /** @param array<string,mixed> $d */
    private function path(array $d): string
    {
        return $this->intents->path($d['mode'], $d['id']).'/review';
    }

    public function show(Request $r, string $intent, CustomerBookingReceipt $receipts): Response
    {
        $d = $this->draft($r, $intent);
        $r->session()->setPreviousUrl($this->path($d));

        if ($this->intents->committed($d)) {
            return Inertia::render('Booking/Success', ['mode' => $d['mode'], 'result' => $receipts->read($d)]);
        }

        return Inertia::render('Booking/Review', ['mode' => $d['mode'], 'intent' => $d['id'], 'state' => $d['state'],
            'departure' => $d['departure_view'] ?? $this->read->departure($d['departure']), 'preview' => $d['preview'] ?? null,
            'notice' => $d['notice'] ?? null, 'operation_key' => $d['operation_key'] ?? null, 'result' => $d['result'] ?? null]);
    }

    public function preview(ReviewRequest $r, string $intent, PricePreview $preview): RedirectResponse
    {
        $d = $this->draft($r, $intent);
        if ($this->intents->committed($d)) {
            return redirect($this->path($d), 303);
        }
        if ($d['state'] !== 'ready') {
            throw ValidationException::withMessages(['travelers' => '请先核对旅客资料；需要协助时请联系 客服。']);
        }
        $d = $this->transport->prepare($r, $d);
        $d['preview'] = null;
        $d['notice'] = null;
        $this->intents->save($r, $d);
        try {
            $d['preview'] = $preview->calculate($this->transport->operation($r, $d, true), $this->transport->command($d));
            $d['departure_view'] = $this->read->departure($d['departure']);
        } catch (ApplicationError $e) {
            $d = $this->refusal($d, $e);
        }
        $this->intents->save($r, $d);

        return redirect($this->path($d), 303);
    }

    public function confirm(ReviewRequest $r, string $intent, BookingService $service): RedirectResponse
    {
        $d = $this->draft($r, $intent);
        if (! isset($d['command'], $d['preview'])) {
            throw ValidationException::withMessages(['review' => '请重新核对最新价格后再确认。']);
        }
        $op = $this->transport->operation($r, $d);
        if (! hash_equals($d['preview']['reviewedPricingFingerprint'], $r->validated('reviewedPricingFingerprint'))) {
            throw ValidationException::withMessages(['review' => '请重新核对最新价格后再确认。']);
        }
        // Durable replay must not be preceded by fresh identity/pricing/capacity checks or new-attempt throttles.
        $completed = $this->intents->committed($d);
        if (! $completed) {
            $key = 'booking-confirm:'.$this->transport->digest($r).':'.hash('sha256', (string) $r->ip());
            foreach (['minute' => [60, (int) config('booking-entry.confirm_per_minute')], 'day' => [86400, (int) config('booking-entry.confirm_per_day')]] as $period => [$seconds, $limit]) {
                if (RateLimiter::tooManyAttempts($key.':'.$period, $limit)) {
                    throw ValidationException::withMessages(['booking' => '提交次数较多，请稍后再试或联系 客服。']);
                }
            }
            RateLimiter::hit($key.':minute', 60);
            RateLimiter::hit($key.':day', 86400);
        }
        try {
            $result = $service->create($op, $this->transport->command($d, $d['preview']['reviewedPricingFingerprint']));
            $prices = array_values((array) $result->pricing);
            $d['result'] = ['reference' => $d['id'], 'status' => $result->status, 'payment' => 'Unpaid',
                'travelers' => count($result->participant_ids), 'total' => ExactNumbers::sumMoney(array_map(fn ($p) => $p->cash_amount, $prices))];
            $d['receipt_purpose'] = 'customer-booking-result-v1';
            $d['notice'] = null;
        } catch (ApplicationError $e) {
            $d = $this->refusal($d, $e);
        }
        $this->intents->save($r, $d);

        return redirect($this->path($d), 303);
    }

    /**
     * @param  array<string,mixed>  $d
     * @return array<string,mixed>
     */
    private function refusal(array $d, ApplicationError $e): array
    {
        if ($e->reasonCode === 'forbidden') {
            abort(403);
        }
        $d['preview'] = null;
        if ($e->reasonCode === 'identity_requires_review') {
            $d['state'] = 'review';
        }
        $d['notice'] = match ($e->reasonCode) {
            'identity_requires_review' => '需要确认这些旅客资料后才能继续，请联系 客服 协助核实。',
            'pricing_review_changed' => '价格已更新，请重新查看价格并核对总额后再确认。',
            'departure_full' => '此班次剩余名额不足，未能完成预订。请查看其他班次。',
            'departure_not_found', 'departure_not_bookable', 'invalid_departure_state', 'trip_start_requires_review' => '此班次暂时无法预订，请选择其他班次或联系 客服。',
            'idempotency_conflict' => '此确认页面已发生变化，请联系 客服 核实预订结果。',
            default => '暂时无法完成预订，请稍后再试或联系 客服。',
        };

        return $d;
    }
}
