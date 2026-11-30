import { activityStatus } from '@/lib/activity-labels';
import { Link } from '@inertiajs/react';
import { ActivityShell } from '@/components/admin/activities';
import {
    operationLink as catalogLink,
    operationCard,
} from '@/components/admin/operations-presentation';
import { Pagination } from '@/components/admin/customers';
import { adminInput } from '@/components/admin/mutation-panel';
import type { CatalogPage } from '@/types/catalog';
import type { AdminActivity } from '@/types/admin-activities';
export default function Index({
    records,
    status,
}: {
    records: CatalogPage<AdminActivity>;
    status: string;
}) {
    return (
        <ActivityShell title="VIP 活动管理">
            <p>
                新报名仅限已注册、有效且确认当天符合 VIP
                条件的客户。只有已确认报名占用名额。
            </p>
            <Link className={catalogLink} href="/admin/activities/create">
                创建活动
            </Link>
            <form
                method="get"
                className="flex flex-wrap items-end gap-3 rounded-xl border bg-muted/40 p-4"
            >
                <label className="grid w-full gap-2 text-sm font-medium sm:w-80">
                    活动状态
                    <select
                        className={adminInput}
                        name="status"
                        defaultValue={status}
                    >
                        <option value="">全部</option>
                        {['Draft', 'Published', 'Archived', 'Cancelled'].map(
                            (s) => (
                                <option key={s} value={s}>
                                    {activityStatus(s)}
                                </option>
                            ),
                        )}
                    </select>
                </label>
                <button className={catalogLink}>筛选</button>
            </form>
            {records.items.length === 0 && (
                <p className="rounded-xl border border-dashed p-6 text-muted-foreground">
                    暂无活动。
                </p>
            )}
            <div className="grid gap-4 md:grid-cols-2">
                {records.items.map((a) => (
                    <article key={a.id} className={operationCard}>
                        <h2 className="text-xl font-semibold">{a.title}</h2>
                        <p>
                            <span className="inline-flex rounded-md bg-accent px-3 py-1 text-sm font-semibold text-primary">
                                {activityStatus(a.status)}
                            </span>
                        </p>
                        <p>开始：{a.starts_at.label}</p>
                        <p>结束：{a.ends_at?.label ?? '未设置'}</p>
                        <p>
                            容量 {a.capacity} · 已确认 {a.confirmed} · 剩余{' '}
                            {a.remaining}
                        </p>
                        <Link
                            className={catalogLink}
                            href={`/admin/activities/${a.id}`}
                        >
                            查看活动
                        </Link>
                    </article>
                ))}
            </div>
            <Pagination pagination={records.pagination} />
        </ActivityShell>
    );
}
