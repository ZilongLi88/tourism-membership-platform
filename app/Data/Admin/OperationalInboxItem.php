<?php

namespace App\Data\Admin;

use App\Support\Presentation\AucklandDates;
use App\Support\Presentation\BookingReference;
use stdClass;

/** Explicit allowlist; never return review payloads, secrets or diagnostic strings. */
final readonly class OperationalInboxItem
{
    public function __construct(private string $category, private stdClass $row) {}

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $r = $this->row;
        [$title, $reason, $destination] = match ($this->category) {
            'settlement' => ['出行结算需核查', '资格或历史证据仍需核查；此页面不能覆盖结算结果。', route('admin.travel.show', ['departure' => $r->destination_id], false)],
            'referral' => ['推荐奖励记录需审核', '推荐生产奖励尚未获准启用；不能从此处发放或补发奖励。', route('admin.customers.referral-events.show', ['customer' => $r->parent_id, 'record' => $r->destination_id], false)],
            'refund' => ['退款对账需核查', '已保存的退款状态与当前对账结果分别保留。请在财务页面核对证据；不代表可修改或转账。', route('admin.refunds.show', ['booking' => $r->parent_id, 'refund' => $r->destination_id], false)],
            'history' => ['历史出行更正影响', '历史出行信息已更正。已有会员及奖励结果保留，仍需审核；未自动重新计算。', route('admin.customers.travel.show', ['customer' => $r->parent_id, 'record' => $r->destination_id], false)],
            'recovery' => ['协助恢复授权历史', '这是已签发凭据的历史，不是待处理申请。正式协助恢复流程尚未启用；到期不等于身份问题已解决。', route('admin.customers.show', ['customer' => $r->destination_id], false)],
            default => throw new \InvalidArgumentException('Unsupported inbox category.'),
        };

        return ['key' => hash('sha256', $this->category.':'.$r->id), 'category' => $this->category, 'title' => $title,
            'record' => $this->category === 'refund' ? BookingReference::display($r->label) : $r->label, 'reason' => $reason, 'source_state' => $r->state, 'actionability' => $r->handling,
            'factual_date' => $r->factual_date, 'recorded_at' => $r->recorded_at === null ? null : AucklandDates::instant($r->recorded_at), 'destination' => $destination];
    }
}
