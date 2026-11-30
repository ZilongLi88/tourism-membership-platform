import { Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import {
    operationTable,
    operationLink,
} from '@/components/admin/operations-presentation';
import AdminLayout from '@/layouts/admin-layout';
import { CustomerProfileHeader } from '@/components/admin/customer-profile';
import type {
    AdminCustomer,
    HistoryRecord,
    HistorySection,
} from '@/types/admin-customers';
import { sections } from '@/types/admin-customers';
import type { CatalogPage } from '@/types/catalog';

export function CustomerShell({
    title,
    customer,
    children,
    readOnly = true,
}: {
    title: string;
    customer?: AdminCustomer;
    children: ReactNode;
    readOnly?: boolean;
}) {
    const path = usePage().url.split('?')[0];
    return (
        <AdminLayout title={title}>
            {customer && (
                <CustomerProfileHeader customer={customer} path={path} />
            )}
            <p className="text-sm text-muted-foreground">
                {readOnly ? '只读资料。' : '操作须有核实依据，并保留审计。'}
                搜索结果不代表身份确认；历史记录与当前状态分别展示。
            </p>
            {children}
        </AdminLayout>
    );
}
export function Pagination({
    pagination,
}: {
    pagination: CatalogPage<never>['pagination'];
}) {
    return (
        <nav
            aria-label="分页"
            className="flex flex-wrap items-center gap-4 py-4"
        >
            <span>
                第 {pagination.page} / {pagination.last_page} 页 · 共{' '}
                {pagination.total} 条
            </span>
            {pagination.previous && (
                <Link
                    className="rounded border px-4 py-3"
                    href={pagination.previous}
                >
                    上一页
                </Link>
            )}
            {pagination.next && (
                <Link
                    className="rounded border px-4 py-3"
                    href={pagination.next}
                >
                    下一页
                </Link>
            )}
        </nav>
    );
}
const labels: Record<string, string> = {
    name: '姓名',
    phone: '电话',
    date_of_birth: '出生日期',
    email: '电子邮箱',
    home_address: '家庭住址',
    registration_source: '注册来源',
    participant_identity_snapshot: '历史参团身份快照',
    id: '记录编号',
    title: '行程（当前名称）',
    booking_id: '订单编号',
    booking_status: '订单状态',
    departure_status: '团期状态',
    starts_at: '出发时间（奥克兰）',
    ends_at: '结束时间（奥克兰）',
    booker: '预订人 / 参团客户',
    travel_status: '参团状态',
    actual_completed_on: '实际完成日期',
    settlement_status: '结算状态',
    registration_state_snapshot: '登记状态快照',
    member_status_snapshot: '客户状态快照',
    membership_level_snapshot: '会员级别快照',
    tour_fee_amount: '团费快照',
    ticket_fee_amount: '门票快照',
    cash_amount: '现金金额快照',
    currency: '币种',
    travel_date: '出行日期',
    source_type: '来源',
    validity_status: '有效性',
    participant_id: '参团记录',
    source_reference: '来源参考',
    verified_at: '核实时间',
    change_type: '变更类型',
    evaluated_on: '评估日期',
    effective_at: '生效时间',
    new_member_status: '客户状态',
    new_level: '会员级别',
    rolling_level: '滚动资格',
    qualification_source: '资格来源',
    actual_travel_days: '实际天数',
    referral_bonus_days: '奖励天数',
    qualifying_days: '资格天数',
    granted_at: '授权时间',
    effective_from: '生效时间',
    expires_at: '到期时间（不含）',
    revoked_at: '撤回记录时间',
    withdrawal_date: '撤回生效日期',
    reason: '原因',
    transaction_type: '记录类型',
    signed_suns: '数量变化',
    business_date: '业务日期',
    posted_at: '入账时间',
    source_booking_id: '来源订单',
    source_participant_id: '来源参团记录',
    reward_rate: '历史奖励比例',
    relationship_id: '关系编号',
    referred_customer_id: '被推荐客户',
    old_referrer_customer_id: '原推荐客户',
    new_referrer_customer_id: '新推荐客户',
    version: '版本',
    relationship_status: '关系状态',
    changed_at: '记录时间',
    referrer_customer_id_snapshot: '推荐客户快照',
    referred_customer_id_snapshot: '被推荐客户快照',
    event_business_date: '事件日期',
    eligibility_outcome: '资格结果',
    bonus_day_outcome: '奖励天数结果',
    processing_status: '处理结果',
    calculated_suns: '计算数量',
    amount_received: '实收金额',
    received_at: '收款时间',
    confirmed_cash_refund_amount: '确认退款额',
    actual_cash_refund_amount: '实际退款额',
    status: '状态',
    confirmed_at: '确认时间',
    executed_at: '执行时间',
};
export function RecordFields({
    record,
    loyalty = false,
}: {
    record: HistoryRecord;
    loyalty?: boolean;
}) {
    return (
        <dl
            className={
                loyalty
                    ? 'grid gap-4 rounded-xl border bg-card p-4 sm:grid-cols-2 sm:p-6 [&>div]:rounded-lg [&>div]:bg-muted/40 [&>div]:p-3'
                    : 'grid gap-4 rounded-lg border p-5 sm:grid-cols-2'
            }
        >
            {Object.entries(record).map(([key, value]) => (
                <div key={key} className="min-w-0">
                    <dt className="text-sm text-muted-foreground">
                        {labels[key] ?? key}
                    </dt>
                    <dd className="pt-1 break-words">{value ?? '未记录'}</dd>
                </div>
            ))}
        </dl>
    );
}
const columns: Record<HistorySection, string[]> = {
    trips: ['title', 'booking_status', 'starts_at'],
    participants: ['travel_status', 'actual_completed_on', 'settlement_status'],
    travel: ['travel_date', 'source_type', 'validity_status'],
    membership: ['evaluated_on', 'new_level', 'qualifying_days'],
    'manual-vip': ['effective_from', 'expires_at', 'withdrawal_date'],
    suns: ['business_date', 'transaction_type', 'signed_suns'],
    referrals: ['changed_at', 'relationship_status', 'version'],
    'referral-events': [
        'event_business_date',
        'eligibility_outcome',
        'calculated_suns',
    ],
    payments: ['received_at', 'amount_received', 'currency'],
    refunds: ['confirmed_at', 'status', 'actual_cash_refund_amount'],
};
export function HistoryTable({
    items,
    section,
    customer,
}: {
    items: HistoryRecord[];
    section: HistorySection;
    customer: string;
}) {
    const loyalty = [
        'membership',
        'manual-vip',
        'suns',
        'referrals',
        'referral-events',
    ].includes(section);
    return (
        <div className="overflow-x-auto rounded-lg border">
            <table className={loyalty ? operationTable : 'w-full text-left'}>
                <caption className="sr-only">{sections[section]}</caption>
                <thead className="bg-muted">
                    <tr>
                        {columns[section].map((k) => (
                            <th className="p-4" key={k}>
                                {labels[k]}
                            </th>
                        ))}
                        <th className="p-4">详情</th>
                    </tr>
                </thead>
                <tbody>
                    {items.map((row) => (
                        <tr className="border-t" key={row.id}>
                            {columns[section].map((k) => (
                                <td
                                    className={loyalty ? 'md:p-4' : 'p-4'}
                                    key={k}
                                >
                                    {loyalty && (
                                        <span className="mb-1 block text-xs text-muted-foreground md:hidden">
                                            {labels[k]}
                                        </span>
                                    )}
                                    <span
                                        className={
                                            loyalty
                                                ? 'font-medium tabular-nums'
                                                : undefined
                                        }
                                    >
                                        {row[k] ?? '未记录'}
                                    </span>
                                </td>
                            ))}
                            <td className={loyalty ? 'md:p-4' : 'p-4'}>
                                <Link
                                    className={
                                        loyalty
                                            ? operationLink
                                            : 'inline-block min-h-11 rounded border px-4 py-3'
                                    }
                                    href={`/admin/customers/${customer}/${section}/${row.id}`}
                                >
                                    查看记录
                                </Link>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
