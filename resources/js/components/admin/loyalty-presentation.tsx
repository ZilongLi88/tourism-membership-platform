import type { ReactNode } from 'react';
import type { HistorySection } from '@/types/admin-customers';
const loyaltyDescriptions: Partial<Record<HistorySection, string>> = {
    membership: '会员资格变更历史，与当前会员状态分别记录。',
    'manual-vip': '核对手动 VIP 授权的生效、到期及撤回记录。',
    suns: '小太阳（Suns）收支记录。每笔数量变化按原始记录展示，不代表当前可用余额。',
    referrals:
        '核对推荐人与被推荐人的关系、版本及生效证据。关系确认不代表奖励已入账。',
    'referral-events':
        '核对推荐资格、处理结果与已入账奖励。未入账记录不代表可用余额。',
};
// Opt in only for membership, Suns and referral history/detail pages.
const loyaltyPresentation =
    'space-y-5 [&>section]:space-y-4 [&>section]:rounded-xl [&>section]:p-4 sm:[&>section]:p-6 [&>div>section]:space-y-4 [&>div>section]:rounded-xl [&>div>section]:p-4 sm:[&>div>section]:p-6 [&_section_p]:break-words [&_section_p]:leading-relaxed [&_section_h3]:border-t [&_section_h3]:pt-4';

export function LoyaltyPresentation({
    section,
    children,
}: {
    section: HistorySection;
    children: ReactNode;
}) {
    const description = loyaltyDescriptions[section];
    if (!description) return <>{children}</>;
    return (
        <div className={loyaltyPresentation}>
            <p className="rounded-xl border bg-muted/40 p-4 text-sm leading-relaxed text-muted-foreground">
                {description}
            </p>
            {children}
        </div>
    );
}
