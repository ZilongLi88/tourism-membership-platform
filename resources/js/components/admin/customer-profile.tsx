import { Link } from '@inertiajs/react';
import { ChevronDown, UserRound } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { customerSectionActive } from '@/lib/admin-navigation';
import { customerNavigationGroups } from '@/lib/customer-navigation';
import type { AdminCustomer } from '@/types/admin-customers';

export function CustomerMembershipBadge({
    customer,
}: {
    customer: AdminCustomer;
}) {
    const level = customer.membership?.effective_level;
    return (
        <Badge
            variant="outline"
            className={
                level === 'VIP'
                    ? 'border-teal-200 bg-teal-50 text-teal-900'
                    : 'border-stone-200 bg-stone-50 text-stone-600'
            }
        >
            {level === 'VIP'
                ? 'VIP'
                : level === 'Normal'
                  ? '普通等级 · Normal'
                  : '会员等级未记录'}
        </Badge>
    );
}

export function CustomerProfileHeader({
    customer: c,
    path,
}: {
    customer: AdminCustomer;
    path: string;
}) {
    const base = `/admin/customers/${c.id}`;
    const linkClass =
        'inline-flex min-h-11 items-center rounded-lg px-3 py-2 text-sm text-slate-600 hover:bg-teal-50 hover:text-teal-900 focus-visible:outline-2 focus-visible:outline-teal-700 aria-[current=page]:bg-teal-50 aria-[current=page]:font-semibold aria-[current=page]:text-teal-900';
    return (
        <section
            aria-label="客户身份与导航"
            className="space-y-5 rounded-xl border border-stone-200 bg-stone-50/60 p-4 sm:p-5"
        >
            <div className="flex flex-col justify-between gap-4 sm:flex-row">
                <div className="flex min-w-0 items-start gap-3">
                    <span className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-white text-teal-900 ring-1 ring-stone-200">
                        <UserRound aria-hidden="true" className="size-5" />
                    </span>
                    <div className="min-w-0 space-y-2">
                        <h2 className="text-xl font-semibold break-words text-slate-900">
                            {c.name}
                        </h2>
                        <div className="flex flex-wrap items-center gap-2 text-xs text-slate-600">
                            <CustomerMembershipBadge customer={c} />
                            <span>
                                {c.registered_at ? '已注册' : 'Guest / 未注册'}
                            </span>
                            <span>客户状态：{c.member_status ?? '未记录'}</span>
                        </div>
                        <p className="text-sm break-words text-slate-600">
                            电话：{c.phone ?? '未记录'}
                            {c.email && (
                                <span className="mt-1 block">
                                    邮箱：{c.email}
                                </span>
                            )}
                        </p>
                    </div>
                </div>
                <Button
                    asChild
                    variant="outline"
                    className="min-h-11 self-start"
                >
                    <Link href="/admin/customers">返回客户列表</Link>
                </Button>
            </div>
            <nav
                aria-label="客户记录"
                className="space-y-3 border-t border-stone-200 pt-4"
            >
                <div className="flex flex-wrap gap-2">
                    <Link
                        className={linkClass}
                        href={base}
                        aria-current={path === base ? 'page' : undefined}
                    >
                        概览 / 账户
                    </Link>
                    <Link
                        className={linkClass}
                        href={`${base}/membership/manage`}
                        aria-current={
                            path === `${base}/membership/manage`
                                ? 'page'
                                : undefined
                        }
                    >
                        会员管理
                    </Link>
                </div>
                <div className="grid items-start gap-2 sm:grid-cols-2 xl:grid-cols-4">
                    {customerNavigationGroups.map((group) => {
                        const active = group.items.some((item) =>
                            customerSectionActive(
                                path,
                                `${base}/${item.suffix}`,
                            ),
                        );
                        return (
                            <details
                                key={`${group.label}-${path}`}
                                open={active}
                                className="group rounded-lg border border-stone-200 bg-white"
                            >
                                <summary className="flex min-h-11 cursor-pointer list-none items-center justify-between gap-2 rounded-lg px-3 py-2 text-sm font-medium text-slate-700 focus-visible:outline-2 focus-visible:outline-teal-700 [&::-webkit-details-marker]:hidden">
                                    {group.label}
                                    <ChevronDown
                                        aria-hidden="true"
                                        className="size-4 shrink-0 transition-transform group-open:rotate-180"
                                    />
                                </summary>
                                <ul className="space-y-1 border-t border-stone-100 p-2">
                                    {group.items.map((item) => (
                                        <li key={item.suffix}>
                                            <Link
                                                className={`${linkClass} w-full`}
                                                href={`${base}/${item.suffix}`}
                                                aria-current={
                                                    customerSectionActive(
                                                        path,
                                                        `${base}/${item.suffix}`,
                                                    )
                                                        ? 'page'
                                                        : undefined
                                                }
                                            >
                                                {item.label}
                                            </Link>
                                        </li>
                                    ))}
                                    {group.label === '资料核实与审核' && (
                                        <>
                                            <li>
                                                <Link
                                                    className={`${linkClass} w-full`}
                                                    href={`/admin/inbox?category=history&customer=${c.id}`}
                                                >
                                                    历史更正影响
                                                </Link>
                                            </li>
                                            <li>
                                                <Link
                                                    className={`${linkClass} w-full`}
                                                    href={`/admin/inbox?category=recovery&customer=${c.id}`}
                                                >
                                                    协助恢复授权历史
                                                </Link>
                                            </li>
                                        </>
                                    )}
                                </ul>
                            </details>
                        );
                    })}
                </div>
            </nav>
        </section>
    );
}
