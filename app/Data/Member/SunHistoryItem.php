<?php

namespace App\Data\Member;

use App\Support\Presentation\AucklandDates;
use stdClass;

final readonly class SunHistoryItem
{
    public function __construct(private stdClass $row) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['id' => $this->row->id, 'type' => $this->row->transaction_type, 'signed_suns' => (string) $this->row->signed_suns,
            'business_date' => $this->row->business_date, 'posted_at' => AucklandDates::instant($this->row->posted_at),
            'label' => match ($this->row->transaction_type) {
                'own_travel_reward' => '旅行获得', 'referral_travel_reward' => '推荐奖励',
                'redemption' => '历史使用', 'redemption_refund' => '退回小太阳', 'manual_adjustment' => '历史调整',
                default => '小太阳记录',
            }];
    }
}
