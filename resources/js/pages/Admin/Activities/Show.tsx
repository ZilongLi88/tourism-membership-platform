import { activityStatus } from '@/lib/activity-labels';
import { Link } from '@inertiajs/react';
import { ActivityShell } from '@/components/admin/activities';
import {
    operationLink as catalogLink,
    operationCard,
} from '@/components/admin/operations-presentation';
import { Pagination } from '@/components/admin/customers';
import type { CatalogPage } from '@/types/catalog';
import type {
    AdminActivity,
    ActivityRegistration,
} from '@/types/admin-activities';
export default function Show({
    activity: a,
    roster,
    before_start,
    history,
}: {
    activity: AdminActivity;
    roster: CatalogPage<ActivityRegistration>;
    before_start: boolean;
    history: {
        action: string;
        at: { label: string };
        reason: string;
        operator: string | null;
    }[];
}) {
    const base = `/admin/activities/${a.id}`;
    const editable = ['Draft', 'Published'].includes(a.status);
    return (
        <ActivityShell title={a.title}>
            <section className={operationCard}>
                <h2 className="text-xl font-semibold">活动详情</h2>
                <p>
                    <span className="inline-flex rounded-md bg-accent px-3 py-1 text-sm font-semibold text-primary">
                        {activityStatus(a.status)}
                    </span>
                </p>
                <p className="whitespace-pre-wrap">{a.description}</p>
                <p>地点：{a.location ?? '未设置'}</p>
                <p>开始（奥克兰）：{a.starts_at.label}</p>
                <p>结束：{a.ends_at?.label ?? '未设置'}</p>
                <p>
                    容量 {a.capacity} · 已确认 {a.confirmed} · 剩余{' '}
                    {a.remaining}
                </p>
                <p>仅已确认报名占用名额；待确认及已取消报名不占名额。</p>
                <div className="flex flex-wrap gap-3">
                    {editable && (
                        <>
                            <Link
                                className={catalogLink}
                                href={base + '/amend'}
                            >
                                修改活动资料
                            </Link>
                            <Link
                                className={catalogLink}
                                href={base + '/archive'}
                            >
                                归档活动
                            </Link>
                        </>
                    )}
                    {a.status === 'Draft' && before_start && (
                        <Link className={catalogLink} href={base + '/publish'}>
                            发布活动
                        </Link>
                    )}
                    {a.status === 'Published' && before_start && (
                        <Link
                            className={catalogLink}
                            href={base + '/customers'}
                        >
                            为客户确认报名
                        </Link>
                    )}
                </div>
                {a.status === 'Archived' && (
                    <p>已归档：不再接受新报名，原有确认名额和历史保留。</p>
                )}
                {!before_start && <p>已到开始时间，不能新增或取消报名。</p>}
                <p>
                    已有确认报名时，不能更改时间或地点。报名时重新核实当前 VIP
                    资格。
                </p>
            </section>
            <section className="space-y-4">
                <h2 className="text-xl font-semibold">报名名单</h2>
                {roster.items.length === 0 && <p>暂无报名。</p>}
                <div className="grid items-start gap-4 xl:grid-cols-2">
                    {roster.items.map((r) => (
                        <article key={r.id} className={operationCard}>
                            <h3 className="font-semibold">
                                <Link
                                    className="underline"
                                    href={`/admin/customers/${r.customer_id}`}
                                >
                                    {r.name}
                                </Link>
                            </h3>
                            <p className="text-sm font-semibold text-primary">
                                {activityStatus(r.status)}
                            </p>
                            <p>登记：{r.registered_at.label}</p>
                            <p>
                                确认：{r.confirmed_at?.label ?? '尚未确认'} ·
                                确认时会员：{r.confirmed_membership ?? '未记录'}
                            </p>
                            {r.status === 'Cancelled' && (
                                <p>
                                    报名已取消，原确认记录仍保留；不能重新确认。
                                </p>
                            )}
                            {before_start &&
                                ['Pending', 'Confirmed'].includes(r.status) && (
                                    <Link
                                        className={catalogLink}
                                        href={`${base}/registrations/${r.id}/cancel`}
                                    >
                                        取消此报名
                                    </Link>
                                )}
                            {r.status === 'Pending' &&
                                before_start &&
                                a.status === 'Published' && (
                                    <Link
                                        className={catalogLink}
                                        href={`${base}/customers/${r.customer_id}/confirm`}
                                    >
                                        核实并确认报名
                                    </Link>
                                )}
                        </article>
                    ))}
                </div>
                <Pagination pagination={roster.pagination} />
            </section>
            <section className="space-y-3">
                <h2 className="text-xl font-semibold">
                    最近操作记录（最多 20 条）
                </h2>
                {history.map((h, i) => (
                    <article
                        className="space-y-2 rounded-lg border bg-muted/30 p-4 break-words"
                        key={i}
                    >
                        <p>
                            {
                                (
                                    {
                                        'activity.created': '创建活动',
                                        'activity.published': '发布活动',
                                        'activity.amended': '修改活动',
                                        'activity.archived': '归档活动',
                                        'activity.registration-confirmed':
                                            '确认报名',
                                        'activity.registration-cancelled':
                                            '取消报名',
                                    } as Record<string, string>
                                )[h.action]
                            }{' '}
                            · {h.at.label} · {h.operator}
                        </p>
                        <p>{h.reason}</p>
                    </article>
                ))}
            </section>
        </ActivityShell>
    );
}
