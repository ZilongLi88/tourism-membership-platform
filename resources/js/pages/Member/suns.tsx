import { useMemberLanguage } from '@/components/member/language';
import { Sun, ReceiptText } from 'lucide-react';
import { MemberPagination } from '@/components/member/pagination';
import { MemberShell } from '@/components/member/portal';
import type { SunHistory } from '@/types/member';

function SunsContent({ suns }: { suns: SunHistory }) {
    const { t } = useMemberLanguage();
    return (
        <>
            <section
                aria-labelledby="suns-balance-heading"
                className="overflow-hidden rounded-2xl border border-border bg-white p-6 text-foreground sm:p-8"
            >
                <div className="flex items-start justify-between gap-4">
                    <div className="space-y-1">
                        <h2
                            id="suns-balance-heading"
                            className="text-base font-medium text-foreground sm:text-lg"
                        >
                            {t('剩余小太阳', 'Remaining Suns')}
                        </h2>
                    </div>
                    <span className="flex size-11 shrink-0 items-center justify-center rounded-2xl border border-border bg-teal-50 text-teal-800 sm:size-12">
                        <Sun
                            aria-hidden="true"
                            className="size-6"
                            strokeWidth={1.5}
                        />
                    </span>
                </div>
                <div className="mt-6 flex min-w-0 flex-wrap items-baseline gap-x-3 gap-y-2 sm:mt-8">
                    <p className="min-w-0 text-4xl leading-tight font-semibold tracking-tight break-all text-teal-800 tabular-nums sm:text-[44px]">
                        {suns.balance}
                    </p>
                    <span className="text-sm font-medium text-muted-foreground sm:text-base">
                        {t('小太阳', 'Suns')}
                    </span>
                </div>
                <p className="mt-6 border-t border-border pt-4 text-sm leading-relaxed text-muted-foreground sm:mt-8">
                    {t(
                        '本页仅展示余额与小太阳明细，暂不提供使用或兑换。',
                        'View your balance and transactions here. Spending and redemption are not available on this page.',
                    )}
                </p>
            </section>
            <section
                aria-labelledby="suns-history-heading"
                className="space-y-4 sm:space-y-5"
            >
                <div className="space-y-1">
                    <h2
                        id="suns-history-heading"
                        className="text-xl font-semibold tracking-tight sm:text-2xl"
                    >
                        {t('小太阳明细', 'Suns Transactions')}
                    </h2>
                </div>
                {suns.items.length ? (
                    <ul className="divide-y overflow-hidden rounded-2xl border bg-card">
                        {suns.items.map((item) => (
                            <li
                                key={item.id}
                                className="grid min-w-0 gap-3 p-5 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center sm:gap-6 sm:p-6"
                            >
                                <div className="min-w-0 space-y-2">
                                    <p className="text-base font-semibold break-words sm:text-lg">
                                        {item.label}
                                    </p>
                                    <div className="flex flex-wrap gap-x-5 gap-y-1 text-sm leading-relaxed text-muted-foreground">
                                        <p>
                                            {t('业务日期：', 'Business date: ')}
                                            {item.business_date}
                                        </p>
                                        <p>
                                            {t('入账：', 'Posted: ')}
                                            <time dateTime={item.posted_at.iso}>
                                                {item.posted_at.label}
                                            </time>
                                        </p>
                                    </div>
                                </div>
                                <p className="text-2xl font-semibold break-all tabular-nums sm:text-right">
                                    {item.signed_suns}
                                </p>
                            </li>
                        ))}
                    </ul>
                ) : (
                    <div className="flex flex-col items-center rounded-2xl border border-dashed bg-card px-6 py-12 text-center sm:py-12">
                        <span className="mb-5 flex size-14 items-center justify-center rounded-2xl bg-teal-50 text-teal-800">
                            <ReceiptText
                                aria-hidden="true"
                                className="size-6"
                                strokeWidth={1.5}
                            />
                        </span>
                        <h3 className="text-base font-semibold sm:text-lg">
                            {t('暂无小太阳明细', 'No Suns transactions yet')}
                        </h3>
                        <p className="mt-3 max-w-sm text-sm leading-relaxed text-muted-foreground">
                            {t(
                                '已入账的小太阳记录会显示在这里，方便您查看每笔变动。',
                                'Posted Suns transactions will appear here so you can follow each change.',
                            )}
                        </p>
                    </div>
                )}
            </section>
            <MemberPagination pagination={suns.pagination} />
        </>
    );
}

export default function Suns(props: { suns: SunHistory }) {
    return (
        <MemberShell title="我的小太阳">
            <SunsContent {...props} />
        </MemberShell>
    );
}
