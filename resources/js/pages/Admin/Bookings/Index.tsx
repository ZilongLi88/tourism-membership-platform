import { Link, useForm } from '@inertiajs/react';
import { CatalogShell } from '@/components/admin/catalog';
import { Pagination } from '@/components/admin/customers';
import { adminInput } from '@/components/admin/mutation-panel';
import { FormErrors } from '@/components/application/form-feedback';
import { Button } from '@/components/ui/button';
import type { ReadList } from '@/types/admin-catalog';
import type { BookingSummary } from '@/types/admin-bookings';
import {
    BookingStatusBadge,
    operationLink,
    operationPrimaryLink,
    operationTable,
} from '@/components/admin/operations-presentation';
import { bookingStatus } from '@/lib/booking-status';
export default function Index({
    records,
    filters,
}: {
    records: ReadList<BookingSummary>;
    filters: Record<string, string>;
}) {
    const form = useForm({
        status: filters.status ?? '',
        booking: filters.booking ?? '',
        booker: filters.booker ?? '',
        departure: filters.departure ?? '',
        tour: filters.tour ?? '',
        from: filters.from ?? '',
        to: filters.to ?? '',
    });
    return (
        <CatalogShell title="预订管理">
            <div className="flex flex-wrap items-center justify-between gap-4">
                <p className="text-sm text-muted-foreground">
                    查找预订，核对旅客、班次与收款记录。日期均为奥克兰时间。
                </p>
                <Link
                    className={operationPrimaryLink}
                    href="/admin/bookings/create"
                >
                    创建预订
                </Link>
            </div>
            <form
                className="space-y-4 rounded-xl border bg-muted/40 p-4 sm:p-5"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.get('/admin/bookings');
                }}
            >
                <h2 className="font-semibold">筛选预订</h2>
                <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    <label>
                        预订状态
                        <select
                            className={adminInput}
                            value={form.data.status}
                            onChange={(e) =>
                                form.setData('status', e.target.value)
                            }
                        >
                            <option value="">全部</option>
                            {[
                                'Pending',
                                'Confirmed',
                                'Completed',
                                'Cancelled',
                            ].map((s) => (
                                <option key={s} value={s}>
                                    {bookingStatus[s]}
                                </option>
                            ))}
                        </select>
                    </label>
                    {(
                        [
                            'booking',
                            'booker',
                            'departure',
                            'tour',
                            'from',
                            'to',
                        ] as const
                    ).map((key, i) => (
                        <label key={key}>
                            {
                                [
                                    '预订编号',
                                    '预订人客户编号',
                                    '班次编号',
                                    '行程编号',
                                    '出发日期从',
                                    '出发日期至',
                                ][i]
                            }
                            <input
                                className={adminInput}
                                type={i >= 4 ? 'date' : 'text'}
                                value={form.data[key]}
                                onChange={(e) =>
                                    form.setData(key, e.target.value)
                                }
                            />
                        </label>
                    ))}
                </div>
                <FormErrors errors={form.errors} />
                <Button disabled={form.processing}>筛选预订</Button>
                <Link className={operationLink} href="/admin/bookings">
                    清除筛选
                </Link>
            </form>
            <p className="rounded-lg bg-muted p-3 text-sm text-muted-foreground">
                金额为已保存的旅客价格总额（含已取消旅客），不是应付余额。收款与预订状态相互独立。
            </p>
            {!records.items.length ? (
                <p className="rounded border p-6">暂无符合条件的预订。</p>
            ) : (
                <div
                    className="overflow-x-auto rounded-xl border"
                    role="region"
                    aria-label="预订列表"
                    tabIndex={0}
                >
                    <table className={operationTable}>
                        {' '}
                        <caption className="sr-only">
                            预订、班次、座位与收款记录
                        </caption>
                        <thead>
                            <tr>
                                {[
                                    '预订 / 预订人',
                                    '行程 / 班次',
                                    '状态 / 座位',
                                    '价格 / 收款事实',
                                    '创建日期',
                                ].map((t) => (
                                    <th scope="col" className="p-4" key={t}>
                                        {t}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {records.items.map((b) => (
                                <tr
                                    key={b.id}
                                    className="border-t hover:bg-muted/30"
                                >
                                    <td className="md:p-4">
                                        <Link
                                            className={operationLink}
                                            href={`/admin/bookings/${b.id}`}
                                        >
                                            {b.booker.name} · 查看预订
                                        </Link>
                                        <details className="mt-2 text-xs text-muted-foreground">
                                            <summary className="cursor-pointer py-1">
                                                预订编号
                                            </summary>
                                            <p className="max-w-52 break-all">
                                                {b.id}
                                            </p>
                                        </details>
                                        <p>
                                            {b.booker.registered
                                                ? '已注册'
                                                : 'Guest'}
                                        </p>
                                    </td>
                                    <td className="md:p-4">
                                        <p className="font-semibold">
                                            {b.departure.title}
                                        </p>
                                        <p className="mt-1 text-muted-foreground">
                                            出发：{b.departure.starts_at.label}
                                        </p>
                                        {b.departure.status === 'Cancelled' && (
                                            <p>班次已取消</p>
                                        )}
                                    </td>
                                    <td className="md:p-4">
                                        <BookingStatusBadge status={b.status} />
                                        <p>
                                            旅客 {b.places} · 占位 {b.reserved}{' '}
                                            · 已取消 {b.cancelled}
                                        </p>
                                    </td>
                                    <td className="md:p-4">
                                        <span className="font-semibold tabular-nums">
                                            已保存价格 NZD {b.captured_total}
                                        </span>
                                        <p>
                                            {b.receipts.count
                                                ? `${b.receipts.count} 笔收款 · NZD ${b.receipts.received}`
                                                : '无收款记录'}
                                        </p>
                                    </td>
                                    <td className="md:p-4">
                                        <span className="text-muted-foreground">
                                            创建：{b.created_at.label}
                                        </span>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            <Pagination pagination={records.pagination} />
        </CatalogShell>
    );
}
