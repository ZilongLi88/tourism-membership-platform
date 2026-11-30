import type { ComponentProps } from 'react';
import { MemberLanguage } from '@/components/member/language-provider';
import { useMemberLanguage } from '@/components/member/language';
import { Link } from '@inertiajs/react';
import { EmptyState } from '@/components/application/states';
import {
    CatalogShell,
    CatalogHero,
    PeriodFilter,
    DepartureFacts,
    CatalogPagination,
    PriceNotice,
} from '@/components/catalog/catalog';
import type {
    CatalogPage,
    CatalogPeriod,
    DepartureSummary,
    TourDetail,
} from '@/types/catalog';

function TourContent({
    tour,
    departures,
    period,
    booking_entries,
}: {
    tour: TourDetail;
    departures: CatalogPage<DepartureSummary>;
    period: CatalogPeriod;
    booking_entries: Record<string, string>;
}) {
    const { t } = useMemberLanguage();
    return (
        <CatalogShell title={tour.title} backPeriod={period}>
            <CatalogHero>
                <h2 className="text-2xl font-semibold sm:text-3xl">
                    {t(
                        '留一点时间，欣赏沿途风景。',
                        'Make time for the journey.',
                    )}
                </h2>
                <p className="text-base">
                    {t(
                        '了解行程，按自己的节奏计划下一次出发。',
                        'Explore the itinerary and plan your next departure at your own pace.',
                    )}
                </p>
            </CatalogHero>
            <section className="max-w-3xl space-y-4">
                <h2 className="text-2xl font-semibold">
                    {t('行程介绍', 'About this tour')}
                </h2>
                <p className="text-base leading-7 break-words whitespace-pre-wrap">
                    {tour.description ??
                        t(
                            '行程介绍暂未提供。',
                            'A tour description has not been provided yet.',
                        )}
                </p>
            </section>
            <section className="space-y-6" aria-labelledby="departures-heading">
                <h2 id="departures-heading" className="text-2xl font-semibold">
                    {t('已发布出发日期', 'Published departures')}
                </h2>
                <PeriodFilter path={`/tours/${tour.id}`} period={period} />
                {departures.items.length === 0 ? (
                    <EmptyState
                        title={t(
                            '此日期范围暂无已发布班次',
                            'No published departures in this period',
                        )}
                        description={t(
                            '请选择其他日期范围。',
                            'Please choose another departure period.',
                        )}
                    />
                ) : (
                    <div className="grid gap-5 md:grid-cols-2">
                        {departures.items.map((departure) => (
                            <article
                                key={departure.id}
                                className="space-y-5 rounded-2xl border bg-card p-6 sm:p-8"
                            >
                                <h3 className="text-base font-semibold text-teal-800">
                                    {t('已发布', 'Published')}
                                </h3>
                                <DepartureFacts departure={departure} />
                                {booking_entries[departure.id] && (
                                    <Link
                                        className="inline-flex min-h-12 items-center rounded-lg bg-[#11766D] px-5 text-base font-semibold text-white"
                                        href={booking_entries[departure.id]}
                                    >
                                        {t(
                                            '填写预订资料',
                                            'Enter booking details',
                                        )}
                                    </Link>
                                )}
                            </article>
                        ))}
                    </div>
                )}
                <CatalogPagination pagination={departures.pagination} />
            </section>
            <PriceNotice />
        </CatalogShell>
    );
}

export default function Tour(props: ComponentProps<typeof TourContent>) {
    return (
        <MemberLanguage>
            <TourContent {...props} />
        </MemberLanguage>
    );
}
