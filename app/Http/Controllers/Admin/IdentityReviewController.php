<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\IdentityReviewRequest;
use App\Policies\AdminReviewPolicy;
use App\Queries\Admin\CustomersRead;
use App\Support\Application\Admin\AssistedRecovery;
use App\Support\Application\Admin\EnrollmentReview;
use App\Support\Application\Admin\ReviewGate;
use App\Support\Application\OperationKeys;
use App\Support\Services\JsonObject;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final readonly class IdentityReviewController
{
    public function __construct(private AdminReviewPolicy $policy, private CustomersRead $customers, private OperationKeys $keys, private ReviewGate $gate) {}

    public function show(Request $request, string $customer): Response
    {
        $kind = (string) $request->route('review_kind');
        ($kind === 'enrollment' ? $this->policy->issueEnrollment($request) : $this->policy->authorizeRecovery($request))->authorize();
        $this->gate->available();
        $identity = $this->customers->identity($customer);
        $profile = DB::table('customers')->where('id', $customer)->first(['display_name', 'phone', 'date_of_birth', 'email', 'home_address', 'registered_at']);
        $account = DB::table('auth_accounts')->where('customer_id', $customer)->first(['disabled_at']);
        $eligible = $kind === 'enrollment' ? $profile->registered_at === null && $account === null : $profile->registered_at !== null && $account !== null && $account->disabled_at === null;
        $result = $request->session()->get('admin_review_result');
        if (! is_array($result) || ($result['customer'] ?? null) !== $customer || ($result['kind'] ?? null) !== $kind) {
            $result = null;
        }

        return Inertia::render('Admin/Customers/Review', ['customer' => $identity, 'kind' => $kind, 'eligible' => $eligible,
            'profile' => ['name' => $profile->display_name, 'phone' => $profile->phone, 'date_of_birth' => $profile->date_of_birth, 'email' => $profile->email, 'home_address' => $profile->home_address],
            'operation_key' => $eligible ? $this->keys->issue($request, 'admin.review.'.$kind, $customer) : null, 'issued' => $result['public'] ?? null]);
    }

    public function issue(IdentityReviewRequest $request, string $customer, EnrollmentReview $enrollment, AssistedRecovery $recovery): RedirectResponse
    {
        $this->gate->attempt($request);
        $this->customers->identity($customer);
        $kind = (string) $request->route('review_kind');
        $operation = $request->operationContext('admin.review.'.$kind, $customer, 'a6-review-v1', new JsonObject((object) []));
        $input = $request->validated();
        if ($kind === 'enrollment') {
            $result = $enrollment->issue($operation, $customer, $request->registrationData(), $input['method'], $input['evidence_reference'], $input['reason']);
        } else {
            $recovery->issue($operation, $customer, $input['pairing_reference'], $input['method'], $input['evidence_reference'], $input['reason']);
            $result = ['completed' => true];
        }
        $request->session()->flash('admin_review_result', ['customer' => $customer, 'kind' => $kind, 'public' => $result]);

        return redirect('/admin/customers/'.$customer.'/'.$kind, 303)->with('application_status', 'completed');
    }
}
