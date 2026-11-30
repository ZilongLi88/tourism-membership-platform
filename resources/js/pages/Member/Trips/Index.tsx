import { useMemberLanguage } from '@/components/member/language';
import { Link } from '@inertiajs/react';
import { EmptyState } from '@/components/application/states';
import { MemberPagination } from '@/components/member/pagination';
import { MemberShell, TripCard } from '@/components/member/portal';
import type { TripGroup, TripPage } from '@/types/member';
function TripsContent({ trips, group }: { trips: TripPage; group: TripGroup }) {
    const { t } = useMemberLanguage();
    const labels = {
        upcoming: t('即将出发／进行中', 'Upcoming'),
        past: t('过往旅程', 'Past'),
        cancelled: t('已取消', 'Cancelled'),
    };
    return (
        <>
            <nav aria-label="旅程分类" className="flex flex-wrap gap-3">
                {(Object.keys(labels) as TripGroup[]).map((value) => (
                    <Link
                        key={value}
                        href={`/member/trips?group=${value}`}
                        aria-current={group === value ? 'page' : undefined}
                        className={`inline-flex min-h-12 items-center rounded-lg border px-4 text-sm font-medium ${group === value ? 'border-teal-200 bg-teal-50 text-teal-800' : 'hover:bg-muted'}`}
                    >
                        {labels[value]}
                    </Link>
                ))}
            </nav>
            {trips.items.length ? (
                <div className="grid gap-6 lg:grid-cols-2">
                    {trips.items.map((trip) => (
                        <TripCard key={trip.id} trip={trip} />
                    ))}
                </div>
            ) : (
                <EmptyState
                    title={t('此分类暂无旅程', 'No trips in this category')}
                    description={t(
                        '可以选择其他分类查看您的行程。',
                        'Choose another category to view your trips.',
                    )}
                />
            )}
            <MemberPagination pagination={trips.pagination} />
        </>
    );
}

export default function Trips(props: { trips: TripPage; group: TripGroup }) {
    return (
        <MemberShell title="我的旅程">
            <TripsContent {...props} />
        </MemberShell>
    );
}
