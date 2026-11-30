import { MemberLandscape } from '@/components/member/landscape';
import { useMemberLanguage } from '@/components/member/language';
import {
    MemberShell,
    Panel,
    MembershipStatus,
} from '@/components/member/portal';
import type { MembershipSummary } from '@/types/member';
function MembershipContent({ membership }: { membership: MembershipSummary }) {
    const { t } = useMemberLanguage();
    return (
        <>
            <div className="grid items-start gap-6 md:grid-cols-2">
                <section className="overflow-hidden rounded-2xl border border-border bg-card">
                    <MemberLandscape compact>
                        <h2 className="text-xl font-semibold">
                            {t('当前资格', 'Your membership')}
                        </h2>
                        <MembershipStatus
                            membership={membership}
                            showDate={false}
                        />
                    </MemberLandscape>
                    <div className="space-y-4 p-6">
                        <p className="text-sm text-muted-foreground">
                            {t('评估日期：', 'Assessed on: ')}
                            {membership.as_of_date}{' '}
                            {t('（奥克兰日期）', '(Auckland)')}
                        </p>
                        {membership.qualification_source === 'manual_grant' && (
                            <p className="text-base">
                                {t(
                                    '您当前享有特别授予的 VIP 资格。旅行累计记录单独保留。',
                                    'You currently hold a specially granted VIP membership. Your travel record is tracked separately.',
                                )}
                            </p>
                        )}
                        <p className="text-muted-foreground">
                            {t(
                                '当前资格按所示日期评估，不表示未来资格或活动参加保证。',
                                'Membership is assessed as of the date shown and does not guarantee future eligibility or activity participation.',
                            )}
                        </p>
                    </div>
                </section>
                <Panel title={t('累计记录', 'Qualifying travel days')}>
                    <p className="text-4xl font-semibold tracking-tight text-teal-800 tabular-nums">
                        {membership.qualifying_days} {t('天', 'days')}
                    </p>
                    <p className="text-base">
                        {t('旅行天数：', 'Travel days: ')}
                        {membership.actual_days} ·{' '}
                        {t('推荐奖励天数：', 'Referral days: ')}
                        {membership.bonus_days}
                    </p>
                    <p className="text-muted-foreground">
                        {t('统计日期：', 'Period: ')}
                        {membership.window_start_exclusive}{' '}
                        {t('之后，至', '(exclusive) to')}{' '}
                        {membership.window_end_inclusive}
                        {t('（含当日）。', '(inclusive).')}
                    </p>
                </Panel>
            </div>
        </>
    );
}

export default function Membership(props: { membership: MembershipSummary }) {
    return (
        <MemberShell title="会员资格">
            <MembershipContent {...props} />
        </MemberShell>
    );
}
