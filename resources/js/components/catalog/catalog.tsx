import { Link, router, usePage } from '@inertiajs/react';
import { CalendarDays, ArrowRight } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import type { ApplicationPageProps } from '@/types/application';
import { useMemberNavigation } from '@/components/member/navigation';
import MemberLayout from '@/layouts/member-layout';
import { useMemberLanguage } from '@/components/member/language';
import type {
    CatalogPage,
    CatalogPeriod,
    DepartureSummary,
} from '@/types/catalog';

export function CatalogShell({
    title,
    children,
    backPeriod,
}: {
    backPeriod?: CatalogPeriod;
    title: string;
    children: ReactNode;
}) {
    const { t } = useMemberLanguage();
    const { auth, navigation } = usePage<ApplicationPageProps>().props;
    const memberNavigation = useMemberNavigation();
    const customer = auth.authenticated && auth.principal.type === 'customer';
    const catalogUrl = navigation?.catalog ?? '/tours';
    const memberHome =
        auth.authenticated && auth.principal.type === 'customer'
            ? navigation?.memberHome
            : null;
    const [loading, setLoading] = useState(false);
    useEffect(() => {
        const start = router.on('start', () => setLoading(true));
        const finish = router.on('finish', () => setLoading(false));
        return () => {
            start();
            finish();
        };
    }, []);
    return (
        <MemberLayout
            publicCatalog={!customer}
            title={title}
            navigation={
                customer
                    ? memberNavigation
                    : [
                          {
                              href: catalogUrl,
                              label: t('探索旅程', 'Explore Tours'),
                              active: true,
                          },
                          ...(!auth.authenticated
                              ? [
                                    {
                                        href: '/login',
                                        label: t('登录', 'Log in'),
                                    },
                                    {
                                        href: '/register',
                                        label: t('注册', 'Register'),
                                    },
                                ]
                              : []),
                      ]
            }
        >
            <nav aria-label="旅程导航" className="flex flex-wrap gap-3">
                {memberHome && (
                    <Link
                        href={memberHome}
                        className="inline-flex min-h-12 items-center rounded-xl border border-teal-700 px-4 py-3 font-medium text-teal-700 hover:bg-teal-50 focus-visible:outline-2"
                    >
                        {t('返回会员中心', 'Back to Member Portal')}
                    </Link>
                )}
                {backPeriod && (
                    <Link
                        href={catalogUrl + '?period=' + backPeriod}
                        className="inline-flex min-h-12 items-center rounded-xl border px-4 py-3 font-medium hover:bg-muted focus-visible:outline-2"
                    >
                        {t('返回旅程列表', 'Back to Tours')}
                    </Link>
                )}
            </nav>
            <div aria-busy={loading} className="space-y-8">
                <p role="status" className={loading ? 'text-lg' : 'sr-only'}>
                    {loading ? t('正在加载旅程…', 'Loading tours…') : ''}
                </p>
                {children}
            </div>
        </MemberLayout>
    );
}
export function CatalogHero({ children }: { children: ReactNode }) {
    return (
        <section className="rounded-2xl bg-[#E8F4F0] p-6 sm:p-8">
            <div className="max-w-3xl space-y-3">{children}</div>
        </section>
    );
}
export function PeriodFilter({
    path,
    period,
}: {
    path: string;
    period: CatalogPeriod;
}) {
    const { t } = useMemberLanguage();
    const labels = {
        upcoming: t('即将出发', 'Upcoming'),
        past: t('过往已发布', 'Past'),
        all: t('全部已发布', 'All published'),
    };
    return (
        <nav
            aria-label={t('出发日期筛选', 'Departure period')}
            className="flex w-fit max-w-full flex-wrap gap-1 rounded-xl border border-border bg-white p-1"
        >
            {(Object.keys(labels) as CatalogPeriod[]).map((value) => (
                <Link
                    key={value}
                    href={`${path}?period=${value}`}
                    aria-current={period === value ? 'page' : undefined}
                    className={`inline-flex min-h-12 items-center rounded-lg px-4 text-base focus-visible:outline-2 ${period === value ? 'bg-teal-50 font-semibold text-teal-900 ring-1 ring-teal-200' : 'text-foreground hover:bg-muted'}`}
                >
                    {labels[value]}
                </Link>
            ))}
        </nav>
    );
}
export function DepartureFacts({ departure }: { departure: DepartureSummary }) {
    const { t } = useMemberLanguage();
    return (
        <div className="space-y-4 text-base">
            <p className="flex items-start gap-3">
                <CalendarDays aria-hidden className="mt-1 size-5 shrink-0" />
                <span>
                    <time dateTime={departure.starts_at.iso}>
                        {departure.starts_at.label}
                    </time>
                    <br />
                    <span className="text-muted-foreground">
                        {t('至 ', 'to ')}
                    </span>
                    <time dateTime={departure.ends_at.iso}>
                        {departure.ends_at.label}
                    </time>
                </span>
            </p>
            <dl className="flex flex-wrap gap-x-8 gap-y-3">
                <div>
                    <dt className="text-sm text-muted-foreground">
                        {t('参考团费', 'Indicative tour fee')} · NZD
                    </dt>
                    <dd className="font-semibold">
                        {departure.indicative_prices.tour_fee ??
                            t('暂未提供', 'Not provided')}
                    </dd>
                </div>
                <div>
                    <dt className="text-sm text-muted-foreground">
                        {t('参考门票费', 'Indicative ticket fee')} · NZD
                    </dt>
                    <dd className="font-semibold">
                        {departure.indicative_prices.ticket_fee ??
                            t('暂未提供', 'Not provided')}
                    </dd>
                </div>
            </dl>
        </div>
    );
}
export function CatalogPagination({
    pagination,
}: {
    pagination: CatalogPage<unknown>['pagination'];
}) {
    const { t } = useMemberLanguage();
    return (
        <nav
            aria-label="分页"
            className="flex flex-wrap items-center justify-between gap-4 border-t pt-6 text-sm"
        >
            <p>
                {t('页码', 'Page')} {pagination.page} · {t('共', 'Total')}{' '}
                {pagination.total}
            </p>
            <div className="flex gap-4">
                {pagination.previous && (
                    <Link
                        className="inline-flex min-h-12 items-center rounded-lg border px-5"
                        href={pagination.previous}
                    >
                        {t('上一页', 'Previous')}
                    </Link>
                )}
                {pagination.next && (
                    <Link
                        className="inline-flex min-h-12 items-center gap-2 rounded-lg border px-5"
                        href={pagination.next}
                    >
                        {t('下一页', 'Next')}
                        <ArrowRight aria-hidden className="size-4" />
                    </Link>
                )}
            </div>
        </nav>
    );
}
export function PriceNotice() {
    const { t } = useMemberLanguage();
    return (
        <p className="rounded-xl bg-muted p-5 text-base leading-relaxed text-muted-foreground">
            {t(
                '价格为当前目录参考值，并非预订报价或价格承诺。时间均为新西兰奥克兰当地时间。本页仅供浏览，暂不提供预订或席位保证。',
                'Prices are indicative catalogue values, not booking quotes or price commitments. Times are local to Auckland, New Zealand. Browsing this page does not secure a booking or guarantee seats.',
            )}
        </p>
    );
}
