import type { AucklandInstant, MembershipSummary } from './member';
export interface AdminCustomer {
    id: string;
    name: string;
    phone: string | null;
    date_of_birth: string | null;
    registered_at: AucklandInstant | null;
    member_status: 'Active' | 'Inactive' | null;
    phone_verified_at: AucklandInstant | null;
    account: { exists: boolean; disabled: boolean };
    membership: MembershipSummary | null;
    email?: string | null;
    home_address?: string | null;
    registration_source?: string | null;
}
export interface CustomerSummary {
    bookings: number;
    travel_facts: number;
    referral_roots: number;
    manual_grants: number;
    suns_balance: string;
    booker_payments: PaymentSummary;
}
export interface PaymentSummary {
    currency: string;
    received: string;
    actual_refunded: string;
}
export type HistoryRecord = Record<string, string | null>;
export const sections = {
    trips: '订单',
    participants: '参团快照',
    travel: '出行记录',
    membership: '会员历史',
    'manual-vip': '手动 VIP 历史',
    suns: '小太阳',
    referrals: '推荐关系',
    'referral-events': '推荐奖励记录',
    payments: '收款记录',
    refunds: '退款记录',
} as const;
export type HistorySection = keyof typeof sections;
