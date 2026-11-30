import { MemberHero } from '@/components/member/hero';
import {
    MemberShell,
    MemberLink,
    MembershipStatus,
    TripCard,
} from '@/components/member/portal';
import { useMemberLanguage } from '@/components/member/language';
import type { MemberDashboard } from '@/types/member';
export default function MemberHome({
    dashboard,
}: {
    dashboard: MemberDashboard;
}) {
    return (
        <MemberShell
            title="会员首页"
            unreadCount={dashboard.unread_notification_count}
        >
            <HomeContent dashboard={dashboard} />
        </MemberShell>
    );
}
function HomeContent({ dashboard }: { dashboard: MemberDashboard }) {
    const { t } = useMemberLanguage();
    return (
        <>
            <MemberHero />
            <div className="grid gap-5 md:grid-cols-2">
                <section className="flex min-w-0 flex-col justify-between gap-6 rounded-2xl border border-border bg-card p-6 sm:p-8">
                    <h2 className="text-xl font-semibold">
                        {t('会员资格', 'Membership')}
                    </h2>
                    <MembershipStatus membership={dashboard.membership} />
                    <div>
                        <MemberLink href="/member/membership">
                            {t('查看会员资格', 'View membership')}
                        </MemberLink>
                    </div>
                </section>
                <section className="flex min-w-0 flex-col justify-between gap-6 rounded-2xl border border-border bg-card p-6 sm:p-8">
                    <h2 className="text-xl font-semibold">
                        {t('剩余小太阳', 'Remaining Suns')}
                    </h2>
                    <p className="text-[40px] leading-tight font-semibold tracking-tight break-all text-teal-800 tabular-nums">
                        {dashboard.suns.balance}
                        <span className="ml-3 text-sm font-normal text-muted-foreground">
                            {t('小太阳', 'Suns')}
                        </span>
                    </p>
                    <div>
                        <MemberLink href="/member/suns">
                            {t('查看小太阳明细', 'View transactions')}
                        </MemberLink>
                    </div>
                </section>
            </div>
            <section className="space-y-5">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 className="text-2xl font-semibold">
                            {t('接下来的旅程', 'Upcoming trips')}
                        </h2>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {t(
                                '即将开始或正在进行：',
                                'Upcoming or in progress: ',
                            )}
                            {dashboard.upcoming_trip_count}
                        </p>
                    </div>
                    <MemberLink href="/member/trips">
                        {t('查看我的旅程', 'My Trips')}
                    </MemberLink>
                </div>
                {dashboard.next_trip ? (
                    <TripCard trip={dashboard.next_trip} />
                ) : (
                    <div className="rounded-2xl border border-dashed border-border bg-card p-8 text-center sm:p-10">
                        <h3 className="text-xl font-semibold">
                            {t('暂无即将出发的旅程', 'No upcoming trips')}
                        </h3>
                        <p className="mx-auto mt-3 max-w-lg text-base leading-7 text-muted-foreground">
                            {t(
                                '探索已发布行程，计划下一次出发。过往行程仍可在“我的旅程”中查看。',
                                'Explore published tours to plan your next trip. Your previous bookings remain in My Trips.',
                            )}
                        </p>
                        <div className="mt-5">
                            <MemberLink href="/tours">
                                {t('探索旅程', 'Explore Tours')}
                            </MemberLink>
                        </div>
                    </div>
                )}
            </section>
        </>
    );
}
