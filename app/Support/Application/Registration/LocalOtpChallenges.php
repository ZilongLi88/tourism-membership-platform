<?php

namespace App\Support\Application\Registration;

use Illuminate\Support\Facades\DB;
use stdClass;

/** Read-only lookup. The normal verifier remains the sole verification authority. */
class LocalOtpChallenges
{
    public function latest(string $phone): ?string
    {
        $id = DB::table('phone_otp_challenges')->where('purpose', 'registration')->where('phone_e164', $phone)
            ->orderByDesc('created_at')->orderByDesc('id')->value('id');

        return is_string($id) ? $id : null;
    }

    public function active(string $id): ?stdClass
    {
        $row = DB::table('phone_otp_challenges')->where('id', $id)->where('purpose', 'registration')
            ->whereNotNull('sent_at')->whereNull('verified_at')->whereNull('invalidated_at')->whereNull('consumed_at')
            ->whereColumn('attempt_count', '<', 'attempt_limit')->whereRaw('expires_at > clock_timestamp()')
            ->where('key_id', config('authentication-proofs.key_id'))->first();
        if ($row === null || DB::table('phone_otp_challenges')->where('purpose', 'registration')
            ->where('intent_id', $row->intent_id)->where('id', '<>', $row->id)
            ->where('created_at', '>=', $row->created_at)->exists()) {
            return null;
        }

        return $row;
    }
}
