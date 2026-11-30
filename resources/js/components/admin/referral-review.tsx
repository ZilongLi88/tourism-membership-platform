import type { AucklandInstant } from '@/types/member';

export type ReferralGate = {
    state: 'review' | 'disabled' | 'configured';
    date: string | null;
};
export type ReferralReview = {
    attendance?: {
        trip: string;
        date: string;
        recorded: AucklandInstant | null;
        status: string | null;
    }[];
    kind: 'relationship' | 'event';
    inviter: string | null;
    invitee: string;
    previous?: string | null;
    version?: number;
    latest?: boolean;
    current?: boolean;
    status: string;
    effective?: AucklandInstant | null;
    recorded?: AucklandInstant | null;
    confirmed?: AucklandInstant | null;
    first_state?: string;
    first_date?: string | null;
    trip?: string;
    date?: string;
    snapshot_at?: AucklandInstant | null;
    membership?: string | null;
    days?: number;
    rate?: number | null;
    calculated?: number | null;
    posted?: number | null;
    posted_at?: AucklandInstant | null;
    eligibility?: string;
    bonus?: string;
    first?: boolean | null;
    correction_review?: boolean;
    activation_date?: string | null;
    date_eligible?: boolean | null;
    historical_enabled?: boolean | null;
};
const states: Record<string, string> = {
    Confirmed: '已确认',
    Pending: '待处理',
    Succeeded: '已处理',
    NeedsReview: '需要审核',
    Eligible: '符合已存资格',
    Ineligible: '不符合已存资格',
    PendingDecision: '待审核',
    Awarded: '已记录奖励日',
    NotFirst: '非首次合资格出行',
    Unknown: '首次出行证据待核实',
    NoneConfirmed: '已核实无此前出行',
    FirstConfirmed: '已核实首次出行',
};
const label = (value?: string) => (value ? (states[value] ?? value) : '未记录');
export function ReferralGateCard({ value }: { value: ReferralGate }) {
    return (
        <section
            className="rounded-lg border border-amber-700 bg-amber-50 p-5 text-slate-950"
            aria-label="推荐奖励运行状态"
        >
            <h2 className="text-xl font-semibold">推荐奖励运行状态</h2>
            <p>
                {value.state === 'review'
                    ? '推荐奖励配置证据不完整，当前记录需要审核。'
                    : value.state === 'disabled'
                      ? '推荐奖励尚未启用。'
                      : '已配置部署证据；具体记录仍须由服务核验。'}
            </p>
            <p>
                此页面仅供核对，不能启用、补发或发放奖励。日期条件不代表生产启用批准。
            </p>
            <p>
                当前配置生效日：{value.date ?? '未配置'}
                。此前事实不追补；已入账历史不会因此改写。
            </p>
        </section>
    );
}
export function ReferralReviewCard({ value: v }: { value: ReferralReview }) {
    return (
        <section className="space-y-2 rounded-lg border p-5">
            <h2 className="text-xl font-semibold">
                {v.kind === 'relationship' ? '推荐关系核对' : '推荐结果核对'}
            </h2>
            <p>
                推荐人：{v.inviter ?? '未确定'} · 被推荐人：{v.invitee}
            </p>
            {v.kind === 'relationship' ? (
                <>
                    <p>
                        版本 {v.version} ·{' '}
                        {v.latest
                            ? '最新记录版本（实际适用仍按生效证据）'
                            : '历史版本'}{' '}
                        · {label(v.status)}
                    </p>
                    <p>
                        {v.current ? '当前生效的已确认版本' : '非当前生效版本'}
                    </p>
                    {v.previous && <p>原推荐人：{v.previous}</p>}
                    <p>生效时间：{v.effective?.label ?? '未记录'}</p>
                    <p>
                        确认时间：{v.confirmed?.label ?? '未确认'} · 记录时间：
                        {v.recorded?.label ?? '未记录'}
                    </p>
                    <p>
                        首次出行证据：{label(v.first_state)} · 事实日期：
                        {v.first_date ?? '尚未核实'}
                    </p>
                    <p>
                        关系记录本身不代表奖励已入账。请查看推荐结果历史；没有结果时，不推算或补造奖励。
                    </p>
                    <h3 className="font-semibold">
                        近期实际出行证据（本页最多50条）
                    </h3>
                    {v.attendance?.map((a, i) => (
                        <p key={i}>
                            {a.trip} · 最后实际出行日：{a.date} · 记录时间：
                            {a.recorded?.label ?? '未记录'} ·{' '}
                            {label(a.status ?? undefined)}
                        </p>
                    ))}
                    <p>
                        出席事实不是已确认的首次推荐奖励；首次归属和启用条件仍须由服务核实。
                    </p>
                </>
            ) : (
                <>
                    <p>
                        来源行程：{v.trip} ·{' '}
                        {v.first === true
                            ? '首次合资格出行'
                            : v.first === false
                              ? '后续出行'
                              : '首次出行待核实'}
                    </p>
                    <p>奖励事实日期：{v.date}（实际合资格出行的最后一天）</p>
                    <p>
                        事件前会员快照：{v.membership ?? '未确定'} · 快照时间：
                        {v.snapshot_at?.label ?? '未记录'}
                    </p>
                    <p>
                        已存合资格天数：{v.days} · 已存每日奖励：
                        {v.rate ?? '未确定'} 阳光
                    </p>
                    <p>
                        处理状态：{label(v.status)} · {label(v.eligibility)} ·{' '}
                        {label(v.bonus)}
                    </p>
                    <p>
                        已入账推荐阳光：{v.posted ?? '无入账记录'} · 入账时间：
                        {v.posted_at?.label ?? '未入账'}
                    </p>
                    <p>
                        原事件启用证据：
                        {v.historical_enabled === true
                            ? '启用'
                            : v.historical_enabled === false
                              ? '停用'
                              : '未记录'}{' '}
                        · 原生效日：{v.activation_date ?? '未记录'}
                    </p>
                    <p>
                        原日期条件：
                        {v.date_eligible === true
                            ? '符合（含生效当日）'
                            : v.date_eligible === false
                              ? '早于生效日，不追补'
                              : '证据不足，不推断'}
                    </p>
                    <p>
                        未入账金额不是可用余额。历史费率使用已存事件前快照，不按今天会员状态重算。
                    </p>
                    {v.correction_review && (
                        <p className="rounded border border-amber-700 bg-amber-50 p-3 text-slate-950">
                            历史事实已更正，需要审核。既有奖励和归属保留，未自动重算或补发。
                        </p>
                    )}
                </>
            )}
        </section>
    );
}
