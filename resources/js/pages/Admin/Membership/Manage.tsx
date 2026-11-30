import {
    operationCard,
    operationLink,
} from '@/components/admin/operations-presentation';
import { useForm, Link } from '@inertiajs/react';
import { CustomerShell, Pagination } from '@/components/admin/customers';
import { MutationPanel, adminInput } from '@/components/admin/mutation-panel';
import { EmptyState } from '@/components/application/states';
import type { MembershipAdminProps, GrantView } from '@/types/admin-membership';
function Expiry({ grant, customer }: { grant: GrantView; customer: string }) {
    const form = useForm({ operation_key: grant.operation_key ?? '' });
    return grant.operation_key ? (
        <MutationPanel
            title="评估到期"
            description={`确认评估到期日 ${grant.exclusive_expiry} 的授权。只评估当前会员状态，不改写历史奖励。`}
            processing={form.processing}
            errors={form.errors}
            onSend={() =>
                form.post(
                    `/admin/customers/${customer}/manual-vip/${grant.id}/evaluate-expiry`,
                    { preserveScroll: true },
                )
            }
        />
    ) : null;
}
export default function Manage({
    customer,
    membership: m,
    today,
    grants,
    operations,
}: MembershipAdminProps) {
    const grant = useForm({
        operation_key: operations.grant ?? '',
        start_date: today,
        reason: '',
        historical_evidence: '',
    });
    const reevaluate = useForm({
        operation_key: operations.reevaluate,
        reason: '',
    });
    return (
        <CustomerShell title="会员管理" customer={customer} readOnly={false}>
            <section className={operationCard}>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-xl font-semibold">当前会员资格</h2>
                    <span className="rounded-lg bg-accent px-3 py-2 font-semibold text-primary">
                        {m.effective_level}
                    </span>
                </div>
                <p className="text-sm text-muted-foreground">
                    评估日期：{m.as_of_date}（奥克兰）
                </p>
                <p>滚动资格：{m.rolling_level} · 资格门槛：12 天</p>
                <dl className="grid gap-3 sm:grid-cols-3">
                    {[
                        ['实际出行', m.actual_days],
                        ['推荐奖励', m.bonus_days],
                        ['合计资格天数', m.qualifying_days],
                    ].map(([label, days]) => (
                        <div key={label} className="rounded-lg bg-muted/50 p-4">
                            <dt className="text-sm text-muted-foreground">
                                {label}
                            </dt>
                            <dd className="mt-2 text-2xl font-semibold text-primary tabular-nums">
                                {days}
                                <span className="ml-1 text-sm font-normal">
                                    天
                                </span>
                            </dd>
                        </div>
                    ))}
                </dl>
                <p>
                    窗口：{m.window_start_exclusive}（不含）至{' '}
                    {m.window_end_inclusive}（含）
                </p>
                <p>
                    当前来源：
                    {m.qualification_source === 'manual_grant'
                        ? '手动 VIP 覆盖'
                        : '滚动资格'}
                    ；客户状态：{m.member_status ?? '未记录'}。
                </p>
                <Link
                    className={operationLink}
                    href={`/admin/customers/${customer.id}/membership`}
                >
                    查看会员历史
                </Link>
            </section>
            <MutationPanel
                title="重新评估当前会员"
                description={`确认重新评估 ${customer.name} 的当前会员资格。此操作保留历史记录，不补发过去奖励。`}
                processing={reevaluate.processing}
                errors={reevaluate.errors}
                onSend={() =>
                    reevaluate.post(
                        `/admin/customers/${customer.id}/membership/reevaluate`,
                        {
                            preserveScroll: true,
                            onSuccess: (page) => {
                                reevaluate.setData(
                                    'operation_key',
                                    (
                                        page.props
                                            .operations as MembershipAdminProps['operations']
                                    ).reevaluate,
                                );
                                reevaluate.setData('reason', '');
                            },
                        },
                    )
                }
            >
                <label className="block space-y-2 text-sm font-medium">
                    评估原因
                    <textarea
                        required
                        className={adminInput}
                        value={reevaluate.data.reason}
                        onChange={(e) =>
                            reevaluate.setData('reason', e.target.value)
                        }
                    />
                </label>
            </MutationPanel>
            {operations.grant && (
                <MutationPanel
                    title="首次授予手动 VIP"
                    description={`客户：${customer.name}；申请开始日：${grant.data.start_date}。期限固定十二个月，到期日不含。当天新授权最早次日开始保护，不追溯发放奖励。原因：${grant.data.reason}`}
                    processing={grant.processing}
                    errors={grant.errors}
                    onSend={() =>
                        grant.post(
                            `/admin/customers/${customer.id}/manual-vip`,
                            { preserveScroll: true },
                        )
                    }
                >
                    <p>
                        仅限已有明确历史客户依据的首次授权。不能续期、回溯或自定义期限。
                    </p>
                    <label className="block space-y-2 text-sm font-medium">
                        申请开始日期
                        <input
                            required
                            type="date"
                            min={today}
                            className={adminInput}
                            value={grant.data.start_date}
                            onChange={(e) =>
                                grant.setData('start_date', e.target.value)
                            }
                        />
                    </label>
                    <label className="block space-y-2 text-sm font-medium">
                        历史客户依据
                        <textarea
                            required
                            className={adminInput}
                            value={grant.data.historical_evidence}
                            onChange={(e) =>
                                grant.setData(
                                    'historical_evidence',
                                    e.target.value,
                                )
                            }
                        />
                    </label>
                    <label className="block space-y-2 text-sm font-medium">
                        授予原因
                        <textarea
                            required
                            className={adminInput}
                            value={grant.data.reason}
                            onChange={(e) =>
                                grant.setData('reason', e.target.value)
                            }
                        />
                    </label>
                </MutationPanel>
            )}
            <section className="space-y-4">
                <h2 className="text-xl font-semibold">手动 VIP 授权历史</h2>
                {grants.items.length === 0 ? (
                    <EmptyState title="尚无手动 VIP 授权" />
                ) : (
                    grants.items.map((g) => (
                        <article className={operationCard} key={g.id}>
                            <h3 className="font-semibold">
                                {g.covers_today
                                    ? '当前保护中'
                                    : g.expired
                                      ? '已到期'
                                      : '当前未覆盖'}
                            </h3>
                            <p>授权时间：{g.authorized_at.label}</p>
                            <p>
                                申请开始：{g.stored_start} · 保护开始：
                                {g.protected_from ?? '无有效保护日期'} ·
                                到期日：{g.exclusive_expiry}（不含）
                            </p>
                            {g.withdrawal_date && (
                                <p>已记录的撤回生效日期：{g.withdrawal_date}</p>
                            )}
                            <p>原因：{g.reason}</p>
                            <Expiry grant={g} customer={customer.id} />
                        </article>
                    ))
                )}
                <Pagination pagination={grants.pagination} />
            </section>
        </CustomerShell>
    );
}
