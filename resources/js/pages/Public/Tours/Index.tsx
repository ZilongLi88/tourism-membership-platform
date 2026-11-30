import type { ComponentProps } from 'react';
import { MemberLanguage } from '@/components/member/language-provider';
import { useMemberLanguage } from '@/components/member/language';
import { Link } from '@inertiajs/react';
import { ArrowUpRight } from 'lucide-react';
import { EmptyState } from '@/components/application/states';
import {
    CatalogShell,
    CatalogHero,
    PeriodFilter,
    DepartureFacts,
    CatalogPagination,
    PriceNotice,
} from '@/components/catalog/catalog';
import type { CatalogPage, CatalogPeriod, TourListItem } from '@/types/catalog';

function ToursContent({
    catalog,
    period,
}: {
    catalog: CatalogPage<TourListItem>;
    period: CatalogPeriod;
}) {
    const { t } = useMemberLanguage();
    return (
        <CatalogShell title="探索旅程">
            <CatalogHero>
                <h2 className="text-2xl leading-tight font-semibold sm:text-3xl">
                    {t(
                        '下一段美好旅程，从这里开始。',
                        'Your next journey starts here.',
                    )}
                </h2>
                <p className="text-base leading-7 text-muted-foreground">
                    {t(
                        '从容了解行程与出发日期，找到适合自己的旅行。',
                        'Browse tours and departure dates to find your next journey.',
                    )}
                </p>
            </CatalogHero>
            <PeriodFilter path="/tours" period={period} />
            {catalog.items.length === 0 ? (
                <EmptyState
                    title={t(
                        '暂无符合日期的旅程',
                        'No tours in this date range',
                    )}
                    description={t(
                        '可以切换日期范围，查看其他已发布行程。',
                        'Choose another period to explore published tours.',
                    )}
                />
            ) : (
                <div className="grid gap-6 md:grid-cols-2">
                    {catalog.items.map((tour) => (
                        <article
                            key={tour.id}
                            className="flex flex-col gap-6 rounded-2xl border border-border bg-card p-6 sm:p-8"
                        >
                            <span className="w-fit rounded-full bg-teal-100 px-3 py-1 text-sm font-semibold text-teal-950">
                                {t('已发布行程', 'Published tour')}
                            </span>
                            <h2 className="text-2xl font-semibold break-words">
                                {tour.title}
                            </h2>
                            {tour.departure && (
                                <DepartureFacts departure={tour.departure} />
                            )}
                            <Link
                                href={`/tours/${tour.id}?period=${period}`}
                                className="mt-auto inline-flex min-h-12 items-center justify-between gap-3 rounded-xl bg-[#11766D] px-5 py-3 text-base font-medium text-white hover:bg-teal-800 focus-visible:outline-2 focus-visible:outline-offset-2"
                            >
                                {t('了解行程', 'View tour')}
                                <span className="sr-only">：{tour.title}</span>
                                <ArrowUpRight aria-hidden className="size-5" />
                            </Link>
                        </article>
                    ))}
                </div>
            )}
            <CatalogPagination pagination={catalog.pagination} />
            <PriceNotice />
        </CatalogShell>
    );
}

export default function Tours(props: ComponentProps<typeof ToursContent>) {
    return (
        <MemberLanguage>
            <ToursContent {...props} />
        </MemberLanguage>
    );
}
