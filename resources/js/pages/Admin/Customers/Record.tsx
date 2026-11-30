import { LoyaltyPresentation } from '@/components/admin/loyalty-presentation';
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
import { Link } from '@inertiajs/react';
import { CustomerShell, RecordFields } from '@/components/admin/customers';
import type {
    AdminCustomer,
    HistoryRecord,
    HistorySection,
    PaymentSummary,
} from '@/types/admin-customers';
import { sections } from '@/types/admin-customers';
export default function Record({
    customer,
    section,
    record,
    payments,
    consequence,
    referral_gate,
    referral_review,
}: {
    customer: AdminCustomer;
    section: HistorySection;
    record: HistoryRecord;
    payments: PaymentSummary | null;
    consequence: TravelConsequence | null;
    referral_gate: ReferralGate | null;
    referral_review: ReferralReview | null;
}) {
    const loyalty = [
        'membership',
        'manual-vip',
        'suns',
        'referrals',
        'referral-events',
    ].includes(section);
    return (
        <CustomerShell title={`${sections[section]}详情`} customer={customer}>
            <LoyaltyPresentation section={section}>
                {referral_gate && <ReferralGateCard value={referral_gate} />}
                {referral_review && (
                    <ReferralReviewCard value={referral_review} />
                )}
                {!referral_review && (
                    <RecordFields record={record} loyalty={loyalty} />
                )}
                {consequence && <TravelConsequenceCard value={consequence} />}
                {section === 'travel' && (
                    <Link
                        className="inline-block rounded border px-4 py-3"
                        href={`/admin/customers/${customer.id}/history/${record.id}/edit`}
                    >
                        核实事实更正
                    </Link>
                )}
                {payments && (
                    <section className="rounded-lg border p-5">
                        <h2 className="text-xl font-semibold">
                            整笔订单收款摘要
                        </h2>
                        <p>
                            {payments.currency} 实收 {payments.received} ·
                            实际退款 {payments.actual_refunded}
                        </p>
                        <p>这是订单总额，不是所选客户个人分摊金额。</p>
                    </section>
                )}
            </LoyaltyPresentation>
        </CustomerShell>
    );
}
