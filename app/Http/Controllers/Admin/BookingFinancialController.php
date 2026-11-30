<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\RecordPaymentRequest;
use App\Policies\AdminPaymentPolicy;
use App\Queries\Admin\BookingFinancialRead;
use App\Services\PaymentService;
use App\Support\Application\HttpOperationContext;
use App\Support\Application\OperationKeys;
use App\Support\Financial\CashSource;
use App\Support\Financial\ReceiptInput;
use App\Support\Presentation\AucklandDates;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final readonly class BookingFinancialController
{
    public function __construct(private AdminPaymentPolicy $policy, private BookingFinancialRead $read,
        private HttpOperationContext $context, private OperationKeys $keys, private Clock $clock) {}

    public function show(Request $request, string $booking): Response
    {
        $this->policy->authorize($request, 'view')->authorize();
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $data = DB::transaction(function () use ($request, $booking, $input): array {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $this->read->detail($booking, $this->context->actor($request), (int) ($input['page'] ?? 1));
        });
        $recorded = $request->session()->get('recorded_receipt');
        $data['recorded_receipt'] = is_array($recorded) && ($recorded['booking'] ?? null) === $booking ? $recorded['receipt'] : null;
        $data['operation_key'] = $this->keys->issue($request, 'payment.record', $booking);
        $data['received_at_default'] = $this->clock->now()->setTimezone('Pacific/Auckland')->format('Y-m-d\TH:i:sP');
        $request->session()->setPreviousUrl('/admin/bookings/'.$booking.'/financials');

        return Inertia::render('Admin/Bookings/Financials', $data);
    }

    public function store(RecordPaymentRequest $request, PaymentService $service, string $booking): RedirectResponse
    {
        $request->session()->setPreviousUrl('/admin/bookings/'.$booking.'/financials');
        $operation = $request->operationContext('payment.record', $booking, 'a9-receipt-v1', new JsonObject((object) []));
        $source = new CashSource('manual-bank-transfer-v1', $request->validated('bank_transaction'));
        $evidence = json_encode(['verification' => $request->validated('evidence'),
            'bank_reference' => $request->validated('bank_reference')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $payment = $service->recordReceipt($operation, new ReceiptInput($booking, $source, $request->validated('amount'),
            CarbonImmutable::parse($request->validated('received_at')), $evidence, payerDescription: $request->validated('payer')));

        return redirect('/admin/bookings/'.$booking.'/financials', 303)->with('application_status', 'completed')
            ->with('recorded_receipt', ['booking' => $booking, 'receipt' => ['amount' => $payment->amount_received,
                'payer' => $payment->payer_description, 'reference' => $source->identity,
                'received_at' => AucklandDates::instant($payment->getRawOriginal('received_at'))]]);
    }
}
