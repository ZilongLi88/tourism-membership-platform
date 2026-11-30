import { Link } from '@inertiajs/react';
import {
    CatalogShell,
    DepartureTable,
    catalogLink,
} from '@/components/admin/catalog';
import { Pagination } from '@/components/admin/customers';
import type { Departure, TourItem, ReadList } from '@/types/admin-catalog';
export default function Index(
    props:
        | { kind: 'tours'; records: ReadList<TourItem> }
        | { kind: 'departures'; records: ReadList<Departure> },
) {
    return (
        <CatalogShell
            title={props.kind === 'tours' ? '行程目录管理' : '出发班次管理'}
        >
            {props.kind === 'tours' ? (
                <>
                    <Link className={catalogLink} href="/admin/tours/create">
                        创建行程
                    </Link>
                    <p>
                        公开目录根据已发布班次显示行程；行程本身没有发布或归档状态。
                    </p>
                    {!props.records.items.length ? (
                        <p className="rounded border p-6">暂无行程。</p>
                    ) : (
                        <div
                            tabIndex={0}
                            role="region"
                            aria-label="可横向滚动的目录表格"
                            className="overflow-x-auto rounded border focus-visible:ring-2"
                        >
                            <table className="w-full min-w-[760px] text-left">
                                <thead>
                                    <tr>
                                        {[
                                            '行程',
                                            '班次',
                                            '下次出发（奥克兰）',
                                        ].map((t) => (
                                            <th className="p-4" key={t}>
                                                {t}
                                            </th>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody>
                                    {props.records.items.map((t) => (
                                        <tr className="border-t" key={t.id}>
                                            <td className="p-4">
                                                <Link
                                                    className={catalogLink}
                                                    href={`/admin/tours/${t.id}`}
                                                >
                                                    {t.title}
                                                </Link>
                                            </td>
                                            <td className="p-4">
                                                共 {t.departure_count} · 已发布{' '}
                                                {t.published_count} · 待出发{' '}
                                                {t.upcoming_count}
                                            </td>
                                            <td className="p-4">
                                                {t.next_at?.label ??
                                                    '暂无待出发班次'}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </>
            ) : (
                <>
                    <p className="rounded-lg bg-muted/50 p-4 text-sm text-muted-foreground">
                        按班次核对出发安排、座位和目录价格。日期均为奥克兰时间；已预留座位包含待确认和未付款预订。
                    </p>
                    <DepartureTable items={props.records.items} operational />
                </>
            )}
            <Pagination pagination={props.records.pagination} />
        </CatalogShell>
    );
}
