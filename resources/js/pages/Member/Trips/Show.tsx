import {
    MemberShell,
    Panel,
    TripCard,
    MemberLink,
} from '@/components/member/portal';
import type { TripDetail } from '@/types/member';
export default function Trip({ trip }: { trip: TripDetail }) {
    return (
        <MemberShell title="旅程详情">
            <MemberLink href="/member/trips">返回我的旅程</MemberLink>
            <TripCard trip={trip} detail />
            <p className="text-base text-muted-foreground">
                行程名称及时间为当前目录信息；下方金额为您本人保存的预订记录。
            </p>
            {trip.is_booker && (
                <Panel title="此预订的报名信息">
                    <p className="text-lg">
                        您是预订人
                        {trip.is_participant
                            ? '，也参加行程。'
                            : '，本人不参加此行程。'}
                    </p>
                    <p className="text-lg">
                        旅客人数：{trip.participant_count}
                    </p>
                    <p className="text-lg">
                        报名时总额（NZD）：{trip.booking_total}
                    </p>
                    <p>
                        该金额为历史报名记录，不代表当前应付余额。如需核对同行人资料或付款，请联系
                        客服。
                    </p>
                </Panel>
            )}
            {trip.own_saved_prices.map((p, i) => (
                <Panel key={i} title="我的预订金额">
                    <div className="space-y-3 text-lg">
                        <div>
                            团费（{p.currency}）：{p.tour_fee}
                        </div>
                        <div>
                            门票费（{p.currency}）：{p.ticket_fee}
                        </div>
                        {p.boat_fee !== null && (
                            <div>
                                船票费（{p.currency}）：{p.boat_fee}
                            </div>
                        )}
                        {p.vip_discount !== null && (
                            <div>
                                团费 VIP 优惠（{p.currency}）：{p.vip_discount}
                            </div>
                        )}
                        <div>
                            现金金额（{p.currency}）：{p.cash}
                        </div>
                        <div>历史使用小太阳：{p.suns_used}</div>
                        <div>
                            已记录小太阳抵扣（{p.currency}）：{p.sun_discount}
                        </div>
                    </div>
                </Panel>
            ))}
            {trip.payments && (
                <Panel title="此订单收付款记录">
                    <p className="text-lg">
                        已收款（{trip.payments.currency}）：
                        {trip.payments.received}
                    </p>
                    <p className="text-lg">
                        已记录退款（{trip.payments.currency}）：
                        {trip.payments.actual_refunded}
                    </p>
                    <p className="text-muted-foreground">
                        仅向预订人展示已记录的收款和退款事实。批准退款不表示钱已汇出；取消不会自动退款。金额不代表应付余额，如需核对进度请联系
                        客服。
                    </p>
                </Panel>
            )}
        </MemberShell>
    );
}
