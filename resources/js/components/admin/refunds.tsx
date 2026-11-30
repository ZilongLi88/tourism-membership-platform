import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { CatalogShell, catalogLink } from '@/components/admin/catalog';
import type { RefundItem, RefundPayment } from '@/types/admin-refunds';
import { refundStatus } from '@/lib/refund-status';
export function RefundShell({
    booking,
    reference,
    title,
    children,
}: {
    booking: string;
    reference: string;
    title: string;
    children: ReactNode;
}) {
    return (
        <CatalogShell title={title}>
            <p className="break-all">预订参考：{reference}</p>
            <nav className="flex flex-wrap gap-3" aria-label="退款导航">
                <Link
                    className={catalogLink}
                    href={'/admin/bookings/' + booking}
                >
                    返回预订详情
                </Link>
                <Link
                    className={catalogLink}
                    href={'/admin/bookings/' + booking + '/financials'}
                >
                    财务汇总与收款
                </Link>
                <Link
                    className={catalogLink}
                    href={'/admin/bookings/' + booking + '/refunds'}
                >
                    退款历史
                </Link>
            </nav>
            <p>
                批准退款与实际汇款分开记录。本系统不转账、不自动退款，也不修改原始收款或报名价格。
            </p>
            {children}
        </CatalogShell>
    );
}
export function RefundSource({ payment }: { payment: RefundPayment }) {
    return (
        <section className="space-y-2 rounded border p-4">
            <h2 className="text-xl font-semibold">原始收款来源</h2>
            <p>
                NZD ${payment.amount} · {payment.payer ?? '已关联付款人'} ·{' '}
                {payment.received_at.label}
            </p>
            <p>此来源尚未占用的退款上限：NZD ${payment.available_source}</p>
            <p>
                上限扣除已记录实际退款和待处理预留，不代表建议退款金额。提交时将重新核对。
            </p>
        </section>
    );
}
export function RefundFacts({ refund: r }: { refund: RefundItem }) {
    return (
        <section className="space-y-2 rounded border p-4 break-words">
            <h2 className="text-xl font-semibold">{r.traveler}</h2>
            <p>当前记录：{refundStatus[r.status] ?? r.status}</p>
            {r.review_required && (
                <p role="status" className="rounded border-2 p-3 font-semibold">
                    退款核对：需人工复核。已保存的实际证据继续有效，不表示执行失败或需要再次汇款。
                </p>
            )}
            <p>批准金额：NZD ${r.authorized}</p>
            <p>
                已记录实际退款：
                {r.actual === null ? '尚未确定 / 未记录' : 'NZD $' + r.actual}
            </p>
            <p>
                批准：{r.authorized_at.label} · {r.authorizer}
            </p>
            <p>批准原因：{r.reason}</p>
            <p>实际汇出时间：{r.executed_at?.label ?? '未记录'}</p>
            <p>银行交易标识：{r.reference ?? '未记录'}</p>
            {r.review_note && <p>核对说明：{r.review_note}</p>}
        </section>
    );
}
