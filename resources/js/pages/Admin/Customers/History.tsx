import { LoyaltyPresentation } from '@/components/admin/loyalty-presentation';
import { Link } from '@inertiajs/react';
import {
    ReferralGateCard,
    ReferralReviewCard,
} from '@/components/admin/referral-review';
import type {
    ReferralGate,
    ReferralReview,
} from '@/components/admin/referral-review';
import { TravelConsequenceCard } from '@/components/admin/travel-consequence';
import type { TravelConsequence } from '@/components/admin/travel-consequence';
import {
    CustomerShell,
    HistoryTable,
    Pagination,
} from '@/components/admin/customers';
import { EmptyState } from '@/components/application/states';
import type {
    AdminCustomer,
    HistoryRecord,
    HistorySection,
} from '@/types/admin-customers';
import { sections } from '@/types/admin-customers';
import type { CatalogPage } from '@/types/catalog';
export default function History({
    customer,
    section,
    history,
}: {
    customer: AdminCustomer;
    section: HistorySection;
    history: CatalogPage<HistoryRecord> & {
        consequences?: Record<string, TravelConsequence>;
        referral_gate: ReferralGate | null;
        referral_reviews: Record<string, ReferralReview>;
    };
}) {
    return (
        <CustomerShell title={sections[section]} customer={customer}>
            <LoyaltyPresentation section={section}>
                <p>
                    以下为所选客户的关联历史记录，不改变当前状态。日期时间使用
                    Pacific/Auckland。
                </p>
                {(section === 'payments' || section === 'refunds') && (
                    <p>
                        关联订单的整笔收款 /
                        退款记录，不代表该客户的个人分摊金额。
                    </p>
                )}
                {history.referral_gate && (
                    <ReferralGateCard value={history.referral_gate} />
                )}
                {Object.entries(history.referral_reviews).map(([id, value]) => (
                    <div key={id} className="space-y-2">
                        <ReferralReviewCard value={value} />
                        <Link
                            className="inline-block rounded border px-4 py-3"
                            href={`/admin/customers/${customer.id}/${section}/${id}`}
                        >
                            查看核对详情
                        </Link>
                    </div>
                ))}
                {history.referral_gate && history.items.length ? null : history
                      .items.length ? (
                    <HistoryTable
                        items={history.items}
                        section={section}
                        customer={customer.id}
                    />
                ) : (
                    <EmptyState
                        title="暂无记录"
                        description="此客户没有该类历史记录。"
                    />
                )}
                {section === 'travel' &&
                    Object.entries(history.consequences ?? {}).map(
                        ([id, value]) => (
                            <TravelConsequenceCard key={id} value={value} />
                        ),
                    )}
                <Pagination pagination={history.pagination} />
            </LoyaltyPresentation>
        </CustomerShell>
    );
}
