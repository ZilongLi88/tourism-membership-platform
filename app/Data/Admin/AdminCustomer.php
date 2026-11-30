<?php

namespace App\Data\Admin;

use App\Support\Presentation\AucklandDates;
use stdClass;

final readonly class AdminCustomer
{
    /** @param array<string, mixed>|null $membership */
    public function __construct(private stdClass $row, private ?array $membership = null) {}

    /** @return array<string, mixed> */
    public function toArray(bool $detail = false): array
    {
        $r = $this->row;
        $data = ['id' => $r->id, 'name' => $r->display_name, 'phone' => $r->phone, 'date_of_birth' => $r->date_of_birth,
            'registered_at' => $r->registered_at === null ? null : AucklandDates::instant($r->registered_at), 'member_status' => $r->member_status,
            'account' => ['exists' => (bool) $r->account_exists, 'disabled' => (bool) $r->account_disabled],
            'phone_verified_at' => $r->phone_verified_at === null ? null : AucklandDates::instant($r->phone_verified_at), 'membership' => $this->membership];
        if ($detail) {
            $data += ['email' => $r->email, 'home_address' => $r->home_address, 'registration_source' => $r->registration_source];
        }

        return $data;
    }
}
