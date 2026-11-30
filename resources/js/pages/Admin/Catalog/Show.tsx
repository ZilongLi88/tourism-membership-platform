import { Link, useForm } from '@inertiajs/react';
import {
    CatalogShell,
    DepartureStatus,
    DepartureTable,
    catalogLink,
} from '@/components/admin/catalog';
import {
    operationCard,
    operationLink,
} from '@/components/admin/operations-presentation';
import { Pagination } from '@/components/admin/customers';
import { MutationPanel, adminInput } from '@/components/admin/mutation-panel';
import type { Tour, Departure, ReadList } from '@/types/admin-catalog';
export default function Show({
    tour,
    departures,
    departure: d,
    operations,
}: {
    tour?: Tour;
    departures?: ReadList<Departure>;
    departure?: Departure;
    operations?: { publish: string | null; cancel: string | null };
}) {
    const publish = useForm({ operation_key: operations?.publish ?? '' });
    const cancel = useForm({
        operation_key: operations?.cancel ?? '',
        reason: '',
    });
    return (
        <CatalogShell title={tour?.title ?? `${d!.tour.title} · 班次详情`}>
            {tour && departures && (
                <>
                    <p className="whitespace-pre-wrap">
                        {tour.description ?? '暂无行程介绍。'}
                    </p>
                    <div className="flex flex-wrap gap-3">
                        <Link
                            className={catalogLink}
                            href={`/admin/tours/${tour.id}/edit`}
                        >
                            修改行程目录
                        </Link>
                        <Link
                            className={catalogLink}
                            href={`/admin/tours/${tour.id}/departures/create`}
                        >
                            创建草稿班次
                        </Link>
                    </div>
                    <h2 className="text-xl font-semibold">班次与历史</h2>
                    <p>
                        待出发的草稿 /
                        已发布班次优先，其他状态和历史班次随后显示。
                    </p>
                    <DepartureTable items={departures.items} />
                    <Pagination pagination={departures.pagination} />
                </>
            )}
            {d && (
                <>
                    <section className={operationCard}>
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <h2 className="text-xl font-semibold">
                                {d.starts_at.label}
                            </h2>
                            <DepartureStatus status={d.status} />
                        </div>
                        <p className="text-sm text-muted-foreground">
                            班次运营 · 以下日期均为奥克兰时间
                        </p>
                        <nav
                            aria-label="班次相关操作"
                            className="flex flex-wrap gap-2"
                        >
                            <Link
                                className={operationLink}
                                href={`/admin/departures/${d.id}/travel`}
                            >
                                出行记录与出席管理
                            </Link>
                            <Link
                                className={operationLink}
                                href={`/admin/bookings?departure=${d.id}`}
                            >
                                查看此班次预订及取消影响
                            </Link>
                            <Link
                                className={operationLink}
                                href={`/admin/tours/${d.tour.id}`}
                            >
                                返回行程
                            </Link>
                        </nav>
                    </section>
                    <div className="grid items-start gap-4 xl:grid-cols-2">
                        <section className={operationCard}>
                            <h2 className="text-xl font-semibold">
                                日期与座位
                            </h2>
                            <p>出发：{d.starts_at.label}</p>
                            <p>结束：{d.ends_at.label}</p>
                            <p>
                                容量：{d.capacity.total ?? '未设置'} · 已预留：
                                {d.capacity.reserved} · 可用：
                                {d.capacity.available ?? '未确定'}
                            </p>
                            <p>
                                待确认 /
                                未付款预订也占用座位；没有自动超时释放。
                            </p>
                            {d.capacity.review_required && (
                                <p
                                    role="alert"
                                    className="font-semibold text-destructive"
                                >
                                    预留人数超过容量，需要核查。不能强制超售。
                                </p>
                            )}
                            <p>
                                历史状态：已取消 {d.capacity.cancelled} · 已出行{' '}
                                {d.capacity.travelled} · 未出席{' '}
                                {d.capacity.no_show}
                                。已开始或关闭班次不显示可预订余位。
                            </p>
                        </section>
                        <section className={operationCard}>
                            <h2 className="text-xl font-semibold">
                                当前商业价格（NZD）
                            </h2>
                            <p>团费：{d.catalog_prices.tour_fee ?? '未提供'}</p>
                            <p>
                                门票：{d.catalog_prices.ticket_fee ?? '未提供'}
                            </p>
                            <p>
                                船 / 渡轮费：
                                {d.catalog_prices.boat_ferry ?? '未提供'}
                            </p>
                            <p>
                                这里不计算旅客最终价格。修改仅影响未来价格输入，不改写已有预订价格。
                            </p>
                        </section>
                    </div>
                    <p className="text-sm text-muted-foreground">
                        创建：{d.created_at.label} · 最近更新：
                        {d.updated_at.label}
                    </p>
                    <section className="space-y-4">
                        <h2 className="text-xl font-semibold">班次管理</h2>
                        {d.can_amend ? (
                            <Link
                                className={operationLink}
                                href={`/admin/departures/${d.id}/edit`}
                            >
                                修改班次容量和价格
                            </Link>
                        ) : (
                            <p>此班次当前不能修改、发布或取消。</p>
                        )}
                        {operations?.publish && (
                            <MutationPanel
                                title="发布班次"
                                description="确认公开此班次。需要明确的正整数容量；此操作不会创建预订。"
                                processing={publish.processing}
                                errors={publish.errors}
                                onSend={() =>
                                    publish.post(
                                        `/admin/departures/${d.id}/publish`,
                                    )
                                }
                            />
                        )}
                        {operations?.cancel && (
                            <MutationPanel
                                title="取消班次"
                                description="确认取消此班次及其未取消预订，并释放受影响座位。这不会退款、移动旅客或执行财务更正。"
                                processing={cancel.processing}
                                errors={cancel.errors}
                                onSend={() =>
                                    cancel.post(
                                        `/admin/departures/${d.id}/cancel`,
                                    )
                                }
                            >
                                <label className="block">
                                    取消原因
                                    <textarea
                                        required
                                        maxLength={2000}
                                        className={adminInput}
                                        value={cancel.data.reason}
                                        onChange={(e) =>
                                            cancel.setData(
                                                'reason',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </label>
                            </MutationPanel>
                        )}
                    </section>
                </>
            )}
        </CatalogShell>
    );
}
