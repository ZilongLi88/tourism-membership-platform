<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Symfony\Component\HttpFoundation\ParameterBag;

/** Exact Customer identity names bypass generic trimming only on approved endpoints. */
final class PreserveCustomerLoginName extends TrimStrings
{
    protected function cleanParameterBag(ParameterBag $bag): void
    {
        $request = request();
        $preserve = $bag->has('name') && (($request->isMethod('POST') && in_array($request->path(), ['login', 'register', 'recovery/identity', 'member/profile'], true))
            || ($request->isMethod('POST') && preg_match('~\Aadmin/customers/[0-9a-fA-F-]{36}/enrollment\z~D', $request->path()) === 1)
            || ($request->isMethod('GET') && in_array($request->path(), ['admin/customers', 'admin/bookings/options'], true)));
        // A8 declarations use the same exact name normalization as the domain.
        $bookingEntry = $request->isMethod('PUT') && preg_match('~\A(?:booking/guest|member/booking)/[0-9a-fA-F-]{36}\z~D', $request->path()) === 1;
        $preserve = $preserve || ($bookingEntry && $bag->has('name'));
        $travelers = $bookingEntry ? ($bag->all()['travelers'] ?? null) : null;
        $name = $bag->all()['name'] ?? null;
        if ($preserve) {
            $bag->remove('name');
        }
        $people = $request->isMethod('POST') && $request->path() === 'admin/bookings/preview' ? ($bag->all()['people'] ?? null) : null;
        parent::cleanParameterBag($bag);
        if (is_array($people)) {
            $cleaned = $bag->all()['people'] ?? [];
            foreach ($people as $index => $person) {
                if (is_array($person) && array_key_exists('name', $person) && isset($cleaned[$index])) {
                    $cleaned[$index]['name'] = $person['name'];
                }
            }
            $bag->set('people', $cleaned);
        }
        if (is_array($travelers)) {
            $cleaned = $bag->all()['travelers'] ?? [];
            foreach ($travelers as $index => $person) {
                if (is_array($person) && array_key_exists('name', $person) && isset($cleaned[$index])) {
                    $cleaned[$index]['name'] = $person['name'];
                }
            }
            $bag->set('travelers', $cleaned);
        }
        if ($preserve) {
            $bag->set('name', $name);
        }
    }
}
