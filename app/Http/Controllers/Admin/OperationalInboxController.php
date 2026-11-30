<?php

namespace App\Http\Controllers\Admin;

use App\Policies\AdminOperationalInboxPolicy;
use App\Queries\Admin\OperationalInboxRead;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final readonly class OperationalInboxController
{
    public function __construct(private AdminOperationalInboxPolicy $policy, private OperationalInboxRead $read) {}

    public function index(Request $request): Response
    {
        $this->policy->view($request)->authorize();
        $filters = array_filter($request->validate([
            'category' => ['sometimes', Rule::in(['settlement', 'referral', 'refund', 'history', 'recovery'])],
            'actionability' => ['nullable', Rule::in(['actionable', 'gated', 'informational'])],
            'customer' => ['nullable', 'uuid'], 'booking' => ['nullable', 'uuid'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]), fn ($v) => $v !== null && $v !== '');

        return DB::transaction(function () use ($filters): Response {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return Inertia::render('Admin/Inbox/Index', $this->read->page($filters));
        });
    }
}
