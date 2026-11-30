import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import {
    operationTable,
    operationLink,
} from '@/components/admin/operations-presentation';
import AdminLayout from '@/layouts/admin-layout';
import type { Departure } from '@/types/admin-catalog';
export const catalogLink =
    'inline-block min-h-11 rounded border px-4 py-3 underline focus-visible:ring-2';
export function CatalogShell({
    title,
    children,
}: {
    title: string;
    children: ReactNode;
}) {
    return <AdminLayout title={title}>{children}</AdminLayout>;
}
const statuses: Record<string, string> = {
    Draft: '草稿',
    Published: '已发布',
    Cancelled: '已取消',
    InProgress: '进行中',
    Completed: '已完成',
};
export function DepartureStatus({ status }: { status: string }) {
    return (
        <span className="inline-block rounded bg-muted px-3 py-1 font-semibold">
            {statuses[status] ?? status}
        </span>
    );
}
export function DepartureTable({
    items,
    operational = false,
}: {
    items: Departure[];
    operational?: boolean;
}) {
    if (!items.length)
        return <p className="rounded border p-6">暂无出发班次。</p>;
    return (
        <div
            tabIndex={0}
            role="region"
            aria-label="可横向滚动的目录表格"
            className="overflow-x-auto rounded border focus-visible:ring-2"
        >
            <table
                className={
                    operational
                        ? operationTable
                        : 'w-full min-w-[760px] text-left'
                }
            >
                <caption className="sr-only">出发班次（奥克兰时间）</caption>
                <thead>
                    <tr>
                        {[
                            '行程 / 日期',
                            '状态',
                            '座位',
                            '商业价格（NZD）',
                            '详情',
                        ].map((t) => (
                            <th scope="col" key={t} className="p-4">
                                {t}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {items.map((d) => (
                        <tr key={d.id} className="border-t">
                            <td className={operational ? 'md:p-4' : 'p-4'}>
                                <span
                                    className={
                                        operational
                                            ? 'font-semibold text-primary'
                                            : undefined
                                    }
                                >
                                    {d.tour.title}
                                </span>
                                <p
                                    className={
                                        operational
                                            ? 'mt-1 text-muted-foreground'
                                            : undefined
                                    }
                                >
                                    {d.starts_at.label}
                                </p>
                            </td>
                            <td className={operational ? 'md:p-4' : 'p-4'}>
                                <DepartureStatus status={d.status} />
                            </td>
                            <td className={operational ? 'md:p-4' : 'p-4'}>
                                {d.capacity.review_required && (
                                    <p className="font-semibold text-destructive">
                                        容量需核查
                                    </p>
                                )}
                                容量 {d.capacity.total ?? '未设置'}
                                <p>
                                    已预留 {d.capacity.reserved} · 可用{' '}
                                    {d.capacity.available ?? '未确定'}
                                </p>
                            </td>
                            <td className={operational ? 'md:p-4' : 'p-4'}>
                                团费 {d.catalog_prices.tour_fee ?? '未设置'}
                                <p>
                                    门票{' '}
                                    {d.catalog_prices.ticket_fee ?? '未设置'} ·
                                    船费{' '}
                                    {d.catalog_prices.boat_ferry ?? '未设置'}
                                </p>
                            </td>
                            <td className={operational ? 'md:p-4' : 'p-4'}>
                                <Link
                                    className={
                                        operational
                                            ? operationLink
                                            : catalogLink
                                    }
                                    href={`/admin/departures/${d.id}`}
                                >
                                    查看班次
                                </Link>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
