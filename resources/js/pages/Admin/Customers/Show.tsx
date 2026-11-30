import { Link } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { CustomerShell, RecordFields } from '@/components/admin/customers';
import { CustomerMembershipBadge } from '@/components/admin/customer-profile';
import { Button } from '@/components/ui/button';
import type { AdminCustomer, CustomerSummary } from '@/types/admin-customers';

export default function Show({
    customer: c,
    summary: s,
}: {
    customer: AdminCustomer;
    summary: CustomerSummary;
}) {
    const base = `/admin/customers/${c.id}`;
    return (
        <CustomerShell title="客户概览" customer={c}>
            <div className="grid items-start gap-6 xl:grid-cols-2">
                <section
                    aria-labelledby="customer-contact-title"
                    className="space-y-3"
                >
                    <h2
                        id="customer-contact-title"
                        className="text-lg font-semibold"
                    >
                        联系资料
                    </h2>
                    <RecordFields
                        record={{
                            name: c.name,
                            phone: c.phone,
                            date_of_birth: c.date_of_birth,
                            email: c.email ?? null,
                            home_address: c.home_address ?? null,
                            registration_source: c.registration_source ?? null,
                        }}
                    />
                </section>
                <section
                    aria-labelledby="customer-account-title"
                    className="space-y-3"
                >
                    <h2
                        id="customer-account-title"
                        className="text-lg font-semibold"
                    >
                        注册与账户
                    </h2>
                    <dl className="grid gap-4 rounded-lg border border-stone-200 bg-stone-50/50 p-5 sm:grid-cols-2">
                        {[
                            [
                                '账户',
                                !c.account.exists
                                    ? '尚无登录账户'
                                    : c.account.disabled
                                      ? '已停用'
                                      : '未停用',
                            ],
                            [
                                '电话验证',
                                c.phone_verified_at?.label ?? '未验证',
                            ],
                            [
                                '注册时间',
                                c.registered_at?.label ?? 'Guest / 未注册',
                            ],
                        ].map(([label, value]) => (
                            <div key={label} className="min-w-0">
                                <dt className="text-sm text-slate-500">
                                    {label}
                                </dt>
                                <dd className="mt-1 break-words text-slate-800">
                                    {value}
                                </dd>
                            </div>
                        ))}
                    </dl>
                    <p className="text-sm text-slate-500">
                        账户与注册状态不代表审核结论。
                    </p>
                </section>
            </div>
            <section
                aria-labelledby="customer-membership-title"
                className="space-y-4 rounded-xl border border-teal-900/10 bg-teal-50/40 p-5"
            >
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h2
                        id="customer-membership-title"
                        className="text-lg font-semibold"
                    >
                        当前会员资格
                    </h2>
                    <CustomerMembershipBadge customer={c} />
                </div>
                {c.membership ? (
                    <>
                        <dl className="grid gap-4 sm:grid-cols-3">
                            <div>
                                <dt className="text-sm text-slate-500">
                                    资格来源
                                </dt>
                                <dd className="mt-1 font-medium">
                                    {c.membership.qualification_source ===
                                    'manual_grant'
                                        ? '手动 VIP'
                                        : '滚动资格'}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-sm text-slate-500">
                                    资格天数
                                </dt>
                                <dd className="mt-1 font-medium tabular-nums">
                                    {c.membership.qualifying_days} 天
                                </dd>
                            </div>
                            <div>
                                <dt className="text-sm text-slate-500">
                                    评估日期（奥克兰）
                                </dt>
                                <dd className="mt-1 font-medium">
                                    {c.membership.as_of_date}
                                </dd>
                            </div>
                        </dl>
                    </>
                ) : (
                    <p className="text-sm text-slate-600">
                        当前会员资格未记录。
                    </p>
                )}
                <Button asChild variant="outline" className="min-h-11">
                    <Link href={`${base}/membership/manage`}>
                        查看会员管理
                        <ArrowRight aria-hidden="true" />
                    </Link>
                </Button>
            </section>
            <section
                aria-labelledby="customer-history-title"
                className="space-y-4"
            >
                <div className="space-y-1">
                    <h2
                        id="customer-history-title"
                        className="text-lg font-semibold"
                    >
                        预订、出行与权益记录
                    </h2>
                    <p className="text-sm text-slate-500">
                        选择分类查看明细。历史记录数不等于有效资格天数。
                    </p>
                </div>
                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    {[
                        {
                            label: '关联订单',
                            value: s.bookings,
                            suffix: 'trips',
                            unit: '笔',
                        },
                        {
                            label: '出行事实记录',
                            value: s.travel_facts,
                            suffix: 'travel',
                            unit: '条',
                        },
                        {
                            label: '手动 VIP 记录',
                            value: s.manual_grants,
                            suffix: 'manual-vip',
                            unit: '条',
                        },
                        {
                            label: '推荐关系记录',
                            value: s.referral_roots,
                            suffix: 'referrals',
                            unit: '条',
                        },
                        {
                            label: '小太阳余额',
                            value: s.suns_balance,
                            suffix: 'suns',
                            unit: '',
                        },
                    ].map(({ label, value, suffix, unit }) => (
                        <Link
                            key={suffix}
                            href={`${base}/${suffix}`}
                            className="group space-y-3 rounded-xl border border-stone-200 bg-white p-5 transition-colors hover:border-teal-700/40 hover:bg-teal-50/30 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700"
                        >
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-sm text-slate-600">
                                    {label}
                                </span>
                                <ArrowRight
                                    aria-hidden="true"
                                    className="size-4 text-slate-400 group-hover:text-teal-800"
                                />
                            </div>
                            <p className="text-2xl font-semibold break-words text-slate-900 tabular-nums">
                                {value}{' '}
                                <span className="text-sm font-normal text-slate-500">
                                    {unit}
                                </span>
                            </p>
                            <span className="text-xs text-teal-800">
                                查看明细
                            </span>
                        </Link>
                    ))}
                </div>
                <p className="text-xs text-slate-500">
                    历史按各页分页读取；会员评估日期：
                    {c.membership?.as_of_date ?? '未记录'}（Pacific/Auckland）。
                </p>
            </section>
            <section
                aria-labelledby="customer-finance-title"
                className="space-y-4 rounded-xl border border-stone-200 bg-stone-50/60 p-5"
            >
                <div className="space-y-1">
                    <h2
                        id="customer-finance-title"
                        className="text-lg font-semibold"
                    >
                        作为预订人的订单收款（NZD）
                    </h2>
                    <p className="text-sm text-slate-500">
                        这是整笔订单金额，不是个人分摊金额。
                    </p>
                </div>
                <dl className="grid gap-4 sm:grid-cols-2">
                    <div>
                        <dt className="text-sm text-slate-500">实收合计</dt>
                        <dd className="mt-1 text-xl font-semibold break-words tabular-nums">
                            NZD {s.booker_payments.received}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-sm text-slate-500">实际退款合计</dt>
                        <dd className="mt-1 text-xl font-semibold break-words tabular-nums">
                            NZD {s.booker_payments.actual_refunded}
                        </dd>
                    </div>
                </dl>
                <div className="flex flex-wrap gap-2">
                    <Button asChild variant="outline" className="min-h-11">
                        <Link href={`${base}/payments`}>收款记录</Link>
                    </Button>
                    <Button asChild variant="outline" className="min-h-11">
                        <Link href={`${base}/refunds`}>退款记录</Link>
                    </Button>
                </div>
            </section>
        </CustomerShell>
    );
}
