<?php

namespace App\Data\Member;

use App\Support\Presentation\AucklandDates;
use stdClass;

/** In-app presentation only. Payload/provider messages never become user-facing HTML/text. */
final readonly class InboxItem
{
    public function __construct(private stdClass $row) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        [$title, $message] = match ($this->row->notification_type) {
            'membership_changed', 'manual_vip_granted' => ['会员资格更新', '您的会员资格记录有更新，可在会员资格页面查看当前状态。'],
            'activity.registration-confirmed' => ['活动确认记录', '您的活动确认记录有更新，可在活动页面查看。'],
            'activity.registration-cancelled' => ['活动记录更新', '您的活动记录有更新，可在活动页面查看当前状态。'],
            'booking.created' => ['报名已提交', '您的预订已收到。请到我的旅程查看最新状态；付款由工作人员线下确认。'],
            'booking.confirmed', 'booking.cancelled', 'participant.cancelled', 'departure.cancelled' => ['旅程记录更新', '您的旅程记录有更新，可在我的旅程页面查看。'],
            'payment.recorded' => ['收款记录更新', '工作人员已记录核实收款。请到我的旅程查看订单收付款记录；这不表示预订状态已改变。'],
            'refund.authorized' => ['退款已批准', '工作人员已批准退款。批准不表示款项已汇出，请联系 客服 了解后续安排。'],
            'refund.execution-recorded', 'refund.reconciled' => ['退款记录更新', '退款执行或核对记录有更新。请到我的旅程查看已记录金额；如需确认处理进度，请联系 客服。'],
            'suns.changed' => ['小太阳记录更新', '您的小太阳记录有更新，可在小太阳页面查看。'],
            default => ['站内通知', '您有一条账户相关通知。如需了解详情，请联系工作人员。'],
        };

        return ['id' => $this->row->id, 'title' => $title, 'message' => $message,
            'created_at' => AucklandDates::instant($this->row->created_at),
            'read_at' => $this->row->read_at === null ? null : AucklandDates::instant($this->row->read_at)];
    }
}
