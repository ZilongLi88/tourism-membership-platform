import { TravelConsequenceCard } from '@/components/admin/travel-consequence';
import type { TravelConsequence } from '@/components/admin/travel-consequence';
import { Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import {
    CatalogShell,
    DepartureStatus,
    catalogLink,
} from '@/components/admin/catalog';
import { Pagination } from '@/components/admin/customers';
import { MutationPanel, adminInput } from '@/components/admin/mutation-panel';
import type { AucklandInstant } from '@/types/member';
import type { ReadList } from '@/types/admin-catalog';

type Person = {
    id: string;
    booking_id: string;
    customer_url: string;
    name: string;
    booking_status: string;
    attendance: string;
    settlement: string | null;
    recorded_at: AucklandInstant | null;
    review: boolean;
    referral_review: boolean;
    operations: Record<string, string>;
    facts: {
        id: string;
        date: string;
        validity: string;
        recorded_at: AucklandInstant;
        corrected: boolean;
        consequence: TravelConsequence | null;
    }[];
};
const states: Record<string, string> = {
    Booked: '待记录',
    Travelled: '已出行',
    NoShow: '未出席',
    Cancelled: '已取消',
    Pending: '待处理',
    Succeeded: '已处理',
    NeedsReview: '需要核对',
    Confirmed: '已确认',
    Completed: '已完成',
};
function Action({
    url,
    operationKey,
    title,
    start = false,
}: {
    url: string;
    operationKey: string;
    title: string;
    start?: boolean;
}) {
    const form = useForm({
        operation_key: operationKey,
        reason: '',
        ...(start ? { source: '', started_at: '' } : {}),
    });
    return (
        <MutationPanel
            title={title}
            description="请核实实际事实。此操作不代表付款，也不会自动退款。"
            processing={form.processing}
            errors={form.errors}
            onSend={() => form.post(url)}
        >
            {start && (
                <>
                    <label className="block">
                        实际开始时间（含时区，例如 2026-10-01T09:00:00+13:00）
                        <input
                            className={adminInput}
                            required
                            value={form.data.started_at}
                            onChange={(e) =>
                                form.setData('started_at', e.target.value)
                            }
                        />
                    </label>
                    <label className="block">
                        核实依据编号
                        <input
                            className={adminInput}
                            required
                            maxLength={512}
                            value={form.data.source}
                            onChange={(e) =>
                                form.setData('source', e.target.value)
                            }
                        />
                    </label>
                </>
            )}
            <label className="block">
                记录说明
                <textarea
                    className={adminInput}
                    required
                    maxLength={2000}
                    value={form.data.reason}
                    onChange={(e) => form.setData('reason', e.target.value)}
                />
            </label>
        </MutationPanel>
    );
}
function Attendance({ p, base }: { p: Person; base: string }) {
    const [dates, setDates] = useState('');
    const form = useForm({
        operation_key: p.operations.attendance,
        attendance: 'Travelled',
        dates: [] as string[],
        source: '',
        reason: '',
        completed_at: null as string | null,
    });
    return (
        <MutationPanel
            title="记录出席情况"
            description="只记录实际参加的日期；未出席不会生成出行天数。"
            processing={form.processing}
            errors={form.errors}
            onSend={() => {
                form.transform((data) => ({
                    ...data,
                    dates:
                        data.attendance === 'NoShow'
                            ? []
                            : dates.split(/[\s,，]+/).filter(Boolean),
                }));
                form.post(base + '/attendance');
            }}
        >
            <div>
                <label className="block" htmlFor={`attendance-${p.id}`}>
                    出席情况
                </label>
                <select
                    id={`attendance-${p.id}`}
                    className={adminInput}
                    value={form.data.attendance}
                    onChange={(e) => form.setData('attendance', e.target.value)}
                >
                    <option value="Travelled">实际出行（可部分日期）</option>
                    <option value="NoShow">未出席</option>
                </select>
            </div>
            {form.data.attendance === 'Travelled' && (
                <label className="block">
                    实际出行日期（奥克兰日期，每行 YYYY-MM-DD）
                    <textarea
                        className={adminInput}
                        required
                        value={dates}
                        onChange={(e) => setDates(e.target.value)}
                    />
                    <span>只填写实际参加的日期，不会自动填满班次日期。</span>
                </label>
            )}
            <label className="block">
                核实依据编号
                <input
                    required
                    maxLength={512}
                    className={adminInput}
                    value={form.data.source}
                    onChange={(e) => form.setData('source', e.target.value)}
                />
            </label>
            <label className="block">
                记录说明
                <textarea
                    required
                    maxLength={2000}
                    className={adminInput}
                    value={form.data.reason}
                    onChange={(e) => form.setData('reason', e.target.value)}
                />
            </label>
        </MutationPanel>
    );
}
export default function Show({
    departure: d,
    roster,
    operations,
    result,
}: {
    departure: {
        id: string;
        title: string;
        status: string;
        starts_at: AucklandInstant;
        ends_at: AucklandInstant;
    };
    roster: ReadList<Person>;
    operations: Record<string, string>;
    result: string | null;
}) {
    const base = `/admin/departures/${d.id}/travel`;
    return (
        <CatalogShell title={`${d.title} · 出行记录`}>
            <Link className={catalogLink} href={`/admin/departures/${d.id}`}>
                返回班次详情
            </Link>
            <DepartureStatus status={d.status} />
            <p>
                计划出发：{d.starts_at.label} · 计划结束：{d.ends_at.label}
            </p>
            <p>
                按实际事实记录。出席、后续处理和班次结束是不同步骤；不以收款状态推定出席。
            </p>
            {result && (
                <p role="status">
                    {result === 'NeedsReview'
                        ? '记录需要进一步核对，尚不能结束班次。'
                        : '记录已保存；请查看当前状态。'}
                </p>
            )}
            {d.status === 'Published' && (
                <Action
                    start
                    url={base + '/start'}
                    operationKey={operations.start}
                    title="记录实际出发"
                />
            )}
            <h2 className="text-2xl font-semibold">旅客出席记录</h2>
            {roster.items.length === 0 && <p>此班次暂无旅客。</p>}
            {roster.items.map((p) => (
                <section key={p.id} className="space-y-4 rounded border p-4">
                    <h3 className="text-xl font-semibold">{p.name}</h3>
                    <p>
                        预订：{states[p.booking_status] ?? p.booking_status} ·
                        出席：{states[p.attendance] ?? p.attendance} ·
                        后续处理：
                        {p.settlement
                            ? (states[p.settlement] ?? p.settlement)
                            : '尚无记录'}
                    </p>
                    <p>记录时间：{p.recorded_at?.label ?? '尚未记录'}</p>
                    <div className="flex flex-wrap gap-3">
                        <Link
                            className={catalogLink}
                            href={`/admin/bookings/${p.booking_id}`}
                        >
                            查看预订
                        </Link>
                        <Link className={catalogLink} href={p.customer_url}>
                            查看客户历史
                        </Link>
                        <Link
                            className={catalogLink}
                            href={`${p.customer_url}/referrals`}
                        >
                            推荐关系核对
                        </Link>
                        <Link
                            className={catalogLink}
                            href={`${p.customer_url}/referral-events`}
                        >
                            推荐结果核对
                        </Link>
                    </div>
                    {(p.review || p.referral_review) && (
                        <p role="status" className="font-semibold">
                            需要核对相关历史。本页不处理推荐奖励，也不会重算已保存的历史奖励。
                        </p>
                    )}
                    <ul className="space-y-2">
                        {p.facts.map((f) => (
                            <li key={f.id}>
                                {f.date} ·{' '}
                                {f.validity === 'Valid' ? '有效' : '无效'}
                                {f.corrected ? ' · 已更正' : ''} · 记录于{' '}
                                {f.recorded_at.label}{' '}
                                <Link
                                    className={catalogLink}
                                    href={`${base}/participants/${p.id}/facts/${f.id}`}
                                >
                                    核对更正
                                </Link>
                                {f.consequence && (
                                    <TravelConsequenceCard
                                        value={f.consequence}
                                    />
                                )}
                            </li>
                        ))}
                    </ul>
                    {d.status === 'InProgress' && p.attendance === 'Booked' && (
                        <Attendance
                            p={p}
                            base={`${base}/participants/${p.id}`}
                        />
                    )}
                    {d.status === 'InProgress' &&
                        p.attendance === 'Travelled' &&
                        p.settlement !== 'Succeeded' && (
                            <Action
                                url={`${base}/participants/${p.id}/settle`}
                                operationKey={p.operations.settle}
                                title="处理已核实出行记录"
                            />
                        )}
                </section>
            ))}
            <Pagination pagination={roster.pagination} />
            {d.status === 'InProgress' && (
                <Action
                    url={base + '/finalize'}
                    operationKey={operations.finalize}
                    title="结束班次出行记录"
                />
            )}
        </CatalogShell>
    );
}
