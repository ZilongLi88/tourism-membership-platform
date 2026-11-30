import type { AucklandInstant } from '@/types/member';

export type TravelConsequence = {
    date: string;
    trip: string | null;
    valid_source: boolean;
    verified_at: AucklandInstant | null;
    decision: {
        date: string;
        membership: string;
        actual_days: number;
        qualifying_days: number;
        manual_vip: boolean;
        threshold_day: boolean;
        recorded_at: AucklandInstant | null;
    } | null;
    own: {
        amount: number;
        date: string;
        posted_at: AucklandInstant | null;
    } | null;
    guest_no_reward: boolean;
    review: boolean;
};

export function TravelConsequenceCard({ value }: { value: TravelConsequence }) {
    const decision = value.decision;
    return (
        <section className="my-3 space-y-2 rounded border bg-slate-50 p-4 text-slate-950">
            <h4 className="text-lg font-semibold">出行日结果 · {value.date}</h4>
            <p>
                {value.trip ?? '历史出行来源'} ·{' '}
                {value.valid_source
                    ? '有效出行来源'
                    : '无效出行来源（不计入当前资格）'}
            </p>
            <p>
                会员资格按同一客户的同一天计一次；Own 小太阳按各自出行来源记录。
            </p>
            {decision ? (
                <>
                    <p>
                        结果对应出行日：{decision.date} · 当日会员资格：
                        {decision.membership === 'VIP' ? 'VIP' : '普通'}
                    </p>
                    <p>
                        当时窗口内实际出行 {decision.actual_days} 天 · 资格合计{' '}
                        {decision.qualifying_days} 天
                    </p>
                    {decision.threshold_day && (
                        <p className="font-semibold">
                            本日达到 12 天资格门槛，当日按 VIP 资格处理。
                        </p>
                    )}
                    {decision.manual_vip && <p>当日适用已授权的人工 VIP。</p>}
                    <p>处理时间：{decision.recorded_at?.label ?? '未记录'}</p>
                </>
            ) : (
                <p>
                    此来源尚无已保存的逐日会员处理结果；不代表普通会员或奖励为零。
                </p>
            )}
            {value.own ? (
                <p className="font-semibold">
                    此来源 Own 小太阳：+{value.own.amount} · 奖励日期：
                    {value.own.date} · 入账时间：{value.own.posted_at?.label}
                </p>
            ) : (
                <p>
                    {value.guest_no_reward
                        ? '访客期间出行不发放 Own 小太阳；后续注册不会补发。'
                        : '此来源尚无 Own 小太阳入账记录。'}
                </p>
            )}
            {value.review && (
                <p role="status" className="font-semibold">
                    历史出行资料已更正或需要核对。已有会员和奖励结果保留，需人工复核；未自动重算后续历史。
                </p>
            )}
        </section>
    );
}
