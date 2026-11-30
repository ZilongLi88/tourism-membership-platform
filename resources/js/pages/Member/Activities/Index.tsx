import { MemberLandscape } from '@/components/member/landscape';
import { useMemberLanguage } from '@/components/member/language';
import { Link } from '@inertiajs/react';
import { EmptyState } from '@/components/application/states';
import { CatalogPagination } from '@/components/catalog/catalog';
import {
    MemberShell,
    Panel,
    MembershipStatus,
} from '@/components/member/portal';
import { ActivityCard } from '@/components/member/activity';
import type { CatalogPage } from '@/types/catalog';
import type { ActivitySummary } from '@/types/community';
import type { MembershipSummary } from '@/types/member';
function ActivitiesContent({
    activities,
    membership,
    group,
}: {
    activities: CatalogPage<ActivitySummary>;
    membership: MembershipSummary;
    group: 'upcoming' | 'history';
}) {
    const { t } = useMemberLanguage();
    return (
        <>
            <section className="overflow-hidden rounded-2xl">
                <MemberLandscape>
                    <h2 className="text-2xl font-semibold">
                        {t('一起发现旅途中的美好', 'Discover more together')}
                    </h2>
                    <p className="text-base">
                        {t(
                            '浏览会员活动，查看参加条件与活动详情。',
                            'Explore member activities, eligibility and event details.',
                        )}
                    </p>
                </MemberLandscape>
            </section>
            <Panel title={t('当前会员资格', 'Current membership')}>
                <MembershipStatus membership={membership} />
                <p className="text-lg">
                    {t(
                        'VIP 资格是参加活动的条件之一。已注册且有效的 VIP 会员可进入活动详情确认报名。名额和资格在提交时重新核实；已有确认记录独立保留。',
                        'VIP membership is one eligibility requirement. Registered members with current VIP status can open activity details to confirm registration. Availability and eligibility are checked again on submission; existing confirmations are retained independently.',
                    )}
                </p>
            </Panel>
            <nav
                aria-label={t('活动分类', 'Activity categories')}
                className="flex flex-wrap gap-3"
            >
                {[
                    {
                        value: 'upcoming',
                        label: t('即将开始／进行中', 'Upcoming / ongoing'),
                    },
                    {
                        value: 'history',
                        label: t('我的活动记录', 'My activity history'),
                    },
                ].map((item) => (
                    <Link
                        key={item.value}
                        href={`/member/activities?group=${item.value}`}
                        aria-current={group === item.value ? 'page' : undefined}
                        className={`inline-flex min-h-12 items-center rounded-xl border px-5 text-lg ${group === item.value ? 'bg-teal-950 text-white' : 'hover:bg-muted'}`}
                    >
                        {item.label}
                    </Link>
                ))}
            </nav>
            {activities.items.length ? (
                <div className="grid gap-6 lg:grid-cols-2">
                    {activities.items.map((activity) => (
                        <ActivityCard key={activity.id} activity={activity} />
                    ))}
                </div>
            ) : (
                <EmptyState
                    title={t('暂无活动记录', 'No activities yet')}
                    description={t(
                        '此分类暂无可查看的活动。',
                        'There are no activities to view in this category.',
                    )}
                />
            )}
            <CatalogPagination pagination={activities.pagination} />
        </>
    );
}

export default function Activities(
    props: Parameters<typeof ActivitiesContent>[0],
) {
    return (
        <MemberShell title="会员活动">
            <ActivitiesContent {...props} />
        </MemberShell>
    );
}
