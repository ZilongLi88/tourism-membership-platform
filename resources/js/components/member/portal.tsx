import { Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { useMemberLanguage } from './language';
import { MemberLanguage } from './language-provider';
import { useMemberNavigation } from './navigation';
import MemberLayout from '@/layouts/member-layout';
import type { MembershipSummary, TripSummary } from '@/types/member';

export function MemberShell(props: {
    title: string;
    children: ReactNode;
    unreadCount?: number;
}) {
    return (
        <MemberLanguage>
            <MemberShellContent {...props} />
        </MemberLanguage>
    );
}
function MemberShellContent({
    title,
    children,
    unreadCount,
}: {
    title: string;
    children: ReactNode;
    unreadCount?: number;
}) {
    const { t } = useMemberLanguage();
    const [busy, setBusy] = useState(false);
    const navigation = useMemberNavigation();
    useEffect(() => {
        const start = router.on('start', () => setBusy(true));
        const finish = router.on('finish', () => setBusy(false));
        return () => {
            start();
            finish();
        };
    }, []);
    return (
        <MemberLayout
            title={title}
            unreadCount={unreadCount}
            navigation={navigation}
        >
            <div aria-busy={busy} className="space-y-8">
                <p role="status" className={busy ? 'text-lg' : 'sr-only'}>
                    {busy ? t('正在加载…', 'Loading…') : ''}
                </p>
                {children}
            </div>
        </MemberLayout>
    );
}
export function Panel({
    title,
    children,
}: {
    title: string;
    children: ReactNode;
}) {
    return (
        <section className="space-y-5 rounded-2xl border border-border bg-card p-6 sm:p-8">
            <h2 className="text-xl font-semibold tracking-tight">{title}</h2>
            {children}
        </section>
    );
}
export function MemberLink({
    href,
    children,
}: {
    href: string;
    children: ReactNode;
}) {
    return (
        <Link
            href={href}
            className="inline-flex min-h-11 items-center justify-center rounded-lg border border-teal-200 px-4 py-2.5 text-sm font-medium text-teal-800 underline-offset-4 hover:bg-teal-50 hover:underline focus-visible:outline-2"
        >
            {children}
        </Link>
    );
}
function statusLabel(value: string, english: boolean) {
    const labels: Record<string, string> = {
        Pending: '待确认 / Pending',
        Confirmed: '已确认 / Confirmed',
        Completed: '已完成 / Completed',
        Cancelled: '已取消 / Cancelled',
        Draft: '尚未发布 / Draft',
        Published: '已发布 / Published',
        InProgress: '进行中 / In progress',
        Booked: '已安排 / Booked',
        Travelled: '已出行 / Travelled',
        NoShow: '未出行 / No show',
    };
    return (
        labels[value]?.split(' / ')[english ? 1 : 0] ??
        (english ? 'Status unavailable' : '状态待更新')
    );
}
export function TripCard({
    trip,
    detail = false,
}: {
    trip: TripSummary;
    detail?: boolean;
}) {
    const { t, locale } = useMemberLanguage();
    return (
        <Panel title={trip.tour_title}>
            <div className="flex flex-wrap gap-2 text-sm font-medium">
                <span className="rounded-full border border-border bg-teal-50 px-3 py-1.5 text-teal-800">
                    {t('订单：', 'Booking: ')}
                    {statusLabel(trip.booking_status, locale === 'en')}
                </span>
                <span className="rounded-full border border-border bg-muted px-3 py-1.5">
                    {t('行程：', 'Departure: ')}
                    {statusLabel(trip.departure_status, locale === 'en')}
                </span>
            </div>
            <dl className="grid gap-4 rounded-xl bg-muted/60 p-4 sm:grid-cols-2">
                <div>
                    <dt className="text-sm text-muted-foreground">
                        {t('出发时间', 'Departure')}
                    </dt>
                    <dd className="mt-1 text-base font-medium">
                        <time dateTime={trip.starts_at.iso}>
                            {trip.starts_at.label}
                        </time>
                    </dd>
                </div>
                <div>
                    <dt className="text-sm text-muted-foreground">
                        {t('结束时间', 'Return')}
                    </dt>
                    <dd className="mt-1 text-base font-medium">
                        <time dateTime={trip.ends_at.iso}>
                            {trip.ends_at.label}
                        </time>
                    </dd>
                </div>
            </dl>
            {trip.own_participants.map((p, i) => (
                <p key={i} className="text-base">
                    {t('我的出行：', 'Traveller: ')}
                    {statusLabel(p.travel_status, locale === 'en')}
                    {p.actual_completed_on &&
                        ` · ${t('完成日期', 'Completed')} ${p.actual_completed_on}`}
                </p>
            ))}
            <p className="text-xs break-all text-muted-foreground">
                {t('查询编号：', 'Reference: ')}
                {trip.reference}
            </p>
            {!detail && (
                <MemberLink href={`/member/trips/${trip.id}`}>
                    {t('查看旅程详情', 'View trip')}
                </MemberLink>
            )}
        </Panel>
    );
}
export function MembershipStatus({
    membership,
    showDate = true,
}: {
    membership: MembershipSummary;
    showDate?: boolean;
}) {
    const { t } = useMemberLanguage();
    return (
        <div className="space-y-3">
            <p
                className={`inline-flex items-center rounded-full border px-4 py-2 text-base font-semibold ${membership.effective_level === 'VIP' ? 'border-[#E5D5B1] bg-[#F8F2E5] text-[#755B2B]' : 'border-teal-200 bg-teal-50 text-teal-800'}`}
            >
                {membership.effective_level === 'VIP'
                    ? t('VIP 会员', 'VIP Member')
                    : t('普通会员', 'Regular Member')}
            </p>
            {showDate && (
                <p className="text-base text-muted-foreground">
                    {t('截至', 'As of')} {membership.as_of_date}{' '}
                    {t('（奥克兰日期）', '(Auckland)')}
                </p>
            )}
        </div>
    );
}
