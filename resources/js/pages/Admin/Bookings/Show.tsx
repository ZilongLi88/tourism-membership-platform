import { Link, useForm } from '@inertiajs/react';
import { CatalogShell } from '@/components/admin/catalog';
import { Pagination } from '@/components/admin/customers';
import { MutationPanel, adminInput } from '@/components/admin/mutation-panel';
import type { BookingDetail } from '@/types/admin-bookings';
import {
    BookingStatusBadge,
    operationCard,
    operationLink,
} from '@/components/admin/operations-presentation';
function Action({
    title,
    url,
    operationKey,
    cancellation = false,
}: {
    title: string;
    url: string;
    operationKey: string;
    cancellation?: boolean;
}) {
    const form = useForm({ operation_key: operationKey, reason: '' });
    return (
        <div
            className={
                cancellation ? 'rounded border-2 border-destructive p-3' : ''
            }
        >
            <MutationPanel
                title={title}
                description={
                    cancellation
                        ? '取消会释放受影响座位，保留价格历史，不会自动退款。'
                        : '确认预订不代表已经收款，也不会改变已保存价格。'
                }
                processing={form.processing}
                errors={form.errors}
                onSend={() => form.post(url)}
            >
                <label className="block">
                    {title}原因
                    <textarea
                        required
                        maxLength={2000}
                        className={adminInput}
                        value={form.data.reason}
                        onChange={(e) => form.setData('reason', e.target.value)}
                    />
                </label>
            </MutationPanel>
        </div>
    );
}
export default function Show({
    booking: b,
    participants,
    capacity,
    payment,
    operations,
}: BookingDetail) {
    return (
        <CatalogShell title="预订详情">
            <section className={operationCard}>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-xl font-semibold">
                        {b.booker.name}的预订
                    </h2>
                    <BookingStatusBadge status={b.status} />
                </div>
                <details className="text-sm text-muted-foreground">
                    <summary className="cursor-pointer py-1">预订编号</summary>
                    <p className="break-all">{b.id}</p>
                </details>
                <p>
                    预订人：
                    <Link
                        className="underline"
                        href={`/admin/customers/${b.booker.id}`}
                    >
                        {b.booker.name}
                    </Link>{' '}
                    · {b.booker.registered ? '已注册' : 'Guest'}
                </p>
                <p>创建：{b.created_at.label}</p>
                {b.completed_at && <p>完成：{b.completed_at.label}</p>}
                {b.confirmed_at && <p>确认：{b.confirmed_at.label}</p>}
                {b.cancelled_at && <p>取消：{b.cancelled_at.label}</p>}
                <Link
                    className={operationLink}
                    href={`/admin/departures/${b.departure.id}`}
                >
                    {b.departure.title} · 查看班次
                </Link>
                <p>出发：{b.departure.starts_at.label}</p>
                <Link
                    className={operationLink}
                    href={`/admin/bookings?departure=${b.departure.id}`}
                >
                    同班次全部预订
                </Link>
                {b.departure.status === 'Cancelled' && (
                    <p className="rounded border border-destructive p-4">
                        班次已取消。请核查下方旅客状态及收款事实；取消不代表退款，也不会自动改订。
                    </p>
                )}
            </section>
            <div className="grid items-start gap-4 xl:grid-cols-2">
                <section className={operationCard}>
                    <h2 className="text-lg font-semibold">座位与容量</h2>
                    <p>
                        班次容量 {capacity.total ?? '未设置'} · 已预留{' '}
                        {capacity.reserved} · 可用{' '}
                        {capacity.available ?? '当前不可预订'}
                    </p>
                    <p>
                        本预订旅客 {b.places} · 占位 {b.reserved} · 已取消 /
                        释放 {b.cancelled}
                    </p>
                    <p>待确认、未收款预订也占位；没有自动到期释放。</p>
                </section>
                <section className={operationCard}>
                    <h2 className="text-xl font-semibold">
                        收款 / 退款事实（只读）
                    </h2>
                    <p>
                        已保存价格总额（含已取消旅客）：NZD {b.captured_total}
                    </p>
                    <p>
                        {payment.receipt_count} 笔收款 · 实收 NZD{' '}
                        {payment.received} · 实际退款 NZD{' '}
                        {payment.actual_refunded}
                    </p>
                    <p>退款预留金额 NZD {payment.reserved}</p>
                    <p>收款记录与报名状态分开。取消报名不会自动退款。</p>
                    <Link
                        className={operationLink}
                        href={'/admin/bookings/' + b.id + '/financials'}
                    >
                        财务明细与记录收款
                    </Link>
                </section>
            </div>
            <section className="space-y-4">
                <h2 className="text-xl font-semibold">旅客与历史价格</h2>
                {participants.items.map((p) => (
                    <article key={p.id} className={operationCard}>
                        <h3 className="text-lg font-semibold">
                            {p.name} <BookingStatusBadge status={p.status} />
                        </h3>
                        <p className="text-sm text-muted-foreground">
                            状态记录：{p.status_at.label}
                        </p>
                        <dl className="grid grid-cols-2 gap-4 rounded-lg bg-muted/50 p-4 lg:grid-cols-3">
                            {Object.entries({
                                定价会员: p.price.membership,
                                原团费: p.price.tour_fee,
                                'VIP 折扣率':
                                    p.price.vip_rate === null
                                        ? null
                                        : `${p.price.vip_rate}%`,
                                'VIP 设置版本': p.price.vip_version,
                                'VIP 折扣金额': p.price.discount,
                                折后团费: p.price.net_tour_fee,
                                门票: p.price.ticket,
                                '船 / 渡轮': p.price.boat,
                                旅客最终金额: p.price.final,
                                '历史 Suns 抵扣': p.price.legacy_sun_discount,
                            }).map(([label, value]) => (
                                <div key={label}>
                                    <dt className="text-sm text-muted-foreground">
                                        {label}
                                    </dt>
                                    <dd className="font-semibold">
                                        {value ?? '历史未记录'}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                        <p>
                            币种 {p.price.currency} · 价格保存：
                            {p.price.captured_at?.label ?? '历史未记录'}
                        </p>
                        <p>
                            价格为创建时历史事实，不随当前目录或会员状态重新计算。
                        </p>
                        {p.operation_key && (
                            <Action
                                key={p.operation_key}
                                title={`取消旅客 ${p.name}`}
                                url={`/admin/bookings/${b.id}/participants/${p.id}/cancel`}
                                operationKey={p.operation_key}
                                cancellation
                            />
                        )}
                    </article>
                ))}
                <Pagination pagination={participants.pagination} />
            </section>
            <section className="space-y-4">
                <h2 className="text-xl font-semibold">预订操作</h2>
                {operations.confirm && (
                    <Action
                        key={operations.confirm}
                        title="确认预订"
                        url={`/admin/bookings/${b.id}/confirm`}
                        operationKey={operations.confirm}
                    />
                )}
                {operations.cancel && (
                    <Action
                        key={operations.cancel}
                        title="取消整笔预订"
                        url={`/admin/bookings/${b.id}/cancel`}
                        operationKey={operations.cancel}
                        cancellation
                    />
                )}
                {!operations.confirm && !operations.cancel && (
                    <p>当前状态不提供预订操作。</p>
                )}
            </section>
        </CatalogShell>
    );
}
