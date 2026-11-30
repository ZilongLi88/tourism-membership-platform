<?php

namespace App\Http\Controllers\Booking;

use App\Http\Requests\Booking\EntryRequest;
use App\Queries\BookingEntryRead;
use App\Support\Application\CustomerBooking\EntryIntent;
use App\Support\Application\PrincipalResolver;
use App\Support\Authentication\IdentityName;
use App\Support\Authentication\PhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

final readonly class EntryController
{
    public function __construct(private EntryIntent $intents, private BookingEntryRead $read, private PrincipalResolver $principals) {}

    private function mode(Request $r): string
    {
        return $r->is('member/*') ? 'member' : 'guest';
    }

    /** @return array<string,mixed>|null */
    private function self(Request $r): ?array
    {
        if ($this->mode($r) !== 'member') {
            return null;
        }
        $p = $this->principals->require($r);
        $c = DB::table('customers')->where('id', $p->ownerId)->whereNotNull('registered_at')->first(['id', 'display_name', 'phone']);
        abort_if($c === null, 403);

        return ['id' => $c->id, 'name' => $c->display_name, 'phone' => $c->phone, 'identity' => 'self'];
    }

    public function entry(Request $r, string $departure): Response
    {
        $self = $this->self($r);

        return Inertia::render('Booking/Entry', ['mode' => $this->mode($r), 'departure' => $this->read->departure($departure),
            'booker' => $self === null ? null : ['name' => $self['name'], 'phone' => $self['phone']]]);
    }

    public function start(EntryRequest $r, string $departure): RedirectResponse
    {
        $this->self($r);
        if ($this->read->departure($departure)['available'] < 1) {
            throw ValidationException::withMessages(['departure' => '当前名额已满，请选择其他班次。']);
        }
        $d = $this->intents->create($r, $departure, $this->mode($r));

        return redirect($this->intents->path($d['mode'], $d['id']), 303);
    }

    public function show(Request $r, string $intent): Response|RedirectResponse
    {
        $d = $this->intents->get($r, $intent, $this->mode($r));
        if ($this->intents->committed($d)) {
            return redirect($this->intents->path($d['mode'], $intent).'/review');
        }
        $self = $this->self($r);
        $r->session()->setPreviousUrl($this->intents->path($d['mode'], $intent));

        return Inertia::render('Booking/People', ['mode' => $d['mode'], 'intent' => $d['id'], 'departure' => $this->read->departure($d['departure']),
            'booker' => $self === null ? null : ['name' => $self['name'], 'phone' => $self['phone']], 'input' => $d['input'], 'state' => $d['state']]);
    }

    /** @return array<string,mixed> */
    private function declared(string $name, ?string $phone, string $field): array
    {
        try {
            return ['id' => (string) Str::uuid(), 'name' => IdentityName::normalize($name), 'phone' => $phone === null || $phone === '' ? null : PhoneNumber::parse($phone)->e164,
                'identity' => 'declared_new', 'pricing_basis' => 'Normal'];
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([$field => '请检查姓名及电话号码。']);
        }
    }

    public function update(EntryRequest $r, string $intent): RedirectResponse
    {
        $d = $this->intents->get($r, $intent, $this->mode($r));
        $path = $this->intents->path($d['mode'], $intent);
        $r->session()->setPreviousUrl($path);
        $input = $r->validated();
        if (! $input['booker_travels'] && count($input['travelers']) === 0) {
            throw ValidationException::withMessages(['travelers' => '请至少添加一位旅客。']);
        }
        $booker = $this->self($r) ?? $this->declared($input['name'], $input['phone'] ?? null, 'name');
        $people = [$booker];
        foreach ($input['travelers'] as $index => $person) {
            $people[] = $this->declared($person['name'], $person['phone'] ?? null, 'travelers.'.$index.'.name');
        }
        $names = array_values(array_map(fn ($p) => $p['name'], array_filter($people, fn ($p) => $p['identity'] === 'declared_new')));
        $conflicts = $this->read->conflicts($names);
        $d['state'] = $conflicts === [] ? 'ready' : 'review';
        // All declarations remain unlinked, including conflicts. Never persist matched Customer IDs.
        $d['people'] = $people;
        $d['input'] = $input;
        $this->read->departure($d['departure']);
        $this->intents->save($r, $d);

        return redirect($path, 303);
    }
}
