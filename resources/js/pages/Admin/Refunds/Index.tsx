import { Link } from '@inertiajs/react';
import { catalogLink } from '@/components/admin/catalog';
import { Pagination } from '@/components/admin/customers';
import { RefundShell, RefundFacts } from '@/components/admin/refunds';
import type { RefundItem } from '@/types/admin-refunds';
import type { CatalogPage } from '@/types/catalog';
export default function Index({
    booking,
    reference,
    history,
    facts,
}: {
    booking: string;
    reference: string;
    history: CatalogPage<RefundItem>;
    facts: { received: string; actual_refunded: string; reserved: string };
}) {
    return (
        <RefundShell
            booking={booking}
            reference={reference}
            title="退款决定与执行记录"
        >
            <section className="rounded border p-4">
                <p>累计收款 NZD ${facts.received}</p>
                <p>已记录实际退款 NZD ${facts.actual_refunded}</p>
                <p>待处理退款预留 NZD ${facts.reserved}</p>
            </section>
            <p>
                新决定请从财务汇总中的一笔原始收款进入，选择已取消旅客。取消班次本身不代替旅客取消证据。
            </p>
            {!history.items.length && <p>暂无退款决定。</p>}
            {history.items.map((r) => (
                <article key={r.id} className="space-y-2">
                    <RefundFacts refund={r} />
                    <Link
                        className={catalogLink}
                        href={'/admin/bookings/' + booking + '/refunds/' + r.id}
                    >
                        查看执行与核对
                    </Link>
                </article>
            ))}
            <Pagination pagination={history.pagination} />
        </RefundShell>
    );
}
