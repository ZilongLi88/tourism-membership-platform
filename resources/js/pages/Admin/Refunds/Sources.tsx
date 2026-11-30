import { Link } from '@inertiajs/react';
import { catalogLink } from '@/components/admin/catalog';
import { Pagination } from '@/components/admin/customers';
import { RefundShell, RefundSource } from '@/components/admin/refunds';
import type { RefundPayment } from '@/types/admin-refunds';
import type { CatalogPage } from '@/types/catalog';
export default function Sources({
    booking,
    reference,
    payment,
    participants,
}: {
    booking: string;
    reference: string;
    payment: RefundPayment;
    participants: CatalogPage<{ id: string; name: string; price: string }>;
}) {
    return (
        <RefundShell
            booking={booking}
            reference={reference}
            title="选择退款关联旅客"
        >
            <RefundSource payment={payment} />
            <h2 className="text-xl font-semibold">已取消旅客</h2>
            {!participants.items.length && (
                <p>没有已取消旅客。取消与退款是独立操作。</p>
            )}
            {participants.items.map((p) => (
                <article key={p.id} className="space-y-3 rounded border p-4">
                    <p>
                        {p.name} · 原始价格 NZD ${p.price}（不修改）
                    </p>
                    <Link
                        className={catalogLink}
                        href={
                            '/admin/bookings/' +
                            booking +
                            '/payments/' +
                            payment.id +
                            '/participants/' +
                            p.id +
                            '/refund'
                        }
                    >
                        审核此旅客退款
                    </Link>
                </article>
            ))}
            <Pagination pagination={participants.pagination} />
        </RefundShell>
    );
}
