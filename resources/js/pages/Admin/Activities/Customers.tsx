import { Link } from '@inertiajs/react';
import { ActivityShell } from '@/components/admin/activities';
import {
    operationLink as catalogLink,
    operationCard,
} from '@/components/admin/operations-presentation';
import { Pagination } from '@/components/admin/customers';
import { adminInput } from '@/components/admin/mutation-panel';
import type { CatalogPage } from '@/types/catalog';
import type { AdminActivity, ActivityCustomer } from '@/types/admin-activities';
export default function Customers({
    activity,
    records,
    search,
}: {
    activity: AdminActivity;
    records: CatalogPage<ActivityCustomer>;
    search: string;
}) {
    return (
        <ActivityShell title="选择报名客户">
            <Link
                className={catalogLink}
                href={`/admin/activities/${activity.id}`}
            >
                返回活动
            </Link>
            <p>
                {activity.title} ·
                选择现有客户后核实资格；此处不创建或合并身份。
            </p>
            <form
                method="get"
                className="flex flex-wrap items-end gap-3 rounded-xl border bg-muted/40 p-4"
            >
                <label className="grid w-full gap-2 text-sm font-medium sm:w-80">
                    客户姓名
                    <input
                        className={adminInput}
                        name="search"
                        defaultValue={search}
                        maxLength={100}
                    />
                </label>
                <button className={catalogLink}>查找</button>
            </form>
            {records.items.length === 0 && (
                <p className="rounded-xl border border-dashed p-6 text-muted-foreground">
                    暂无匹配客户，请核对姓名后重新查找。
                </p>
            )}
            <div className="grid gap-4 md:grid-cols-2">
                {records.items.map((c) => (
                    <article key={c.id} className={operationCard}>
                        <h2 className="font-semibold">{c.name}</h2>
                        <p>
                            {c.registered ? '已注册' : '未注册'} ·{' '}
                            {c.status === 'Active' ? '有效' : '非有效会员'}
                        </p>
                        <Link
                            className={catalogLink}
                            href={`/admin/activities/${activity.id}/customers/${c.id}/confirm`}
                        >
                            核实此客户报名
                        </Link>
                    </article>
                ))}
            </div>
            <Pagination pagination={records.pagination} />
        </ActivityShell>
    );
}
