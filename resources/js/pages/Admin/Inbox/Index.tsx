import {
    operationLink as catalogLink,
    operationCard,
} from '@/components/admin/operations-presentation';
import { Link } from '@inertiajs/react';
import { CatalogShell } from '@/components/admin/catalog';
import { CatalogPagination } from '@/components/catalog/catalog';
import type { CatalogPage } from '@/types/catalog';

type Item = {
    key: string;
    title: string;
    record: string;
    reason: string;
    source_state: string;
    actionability: 'actionable' | 'gated' | 'informational';
    factual_date: string | null;
    recorded_at: { label: string; iso: string } | null;
    destination: string;
};
const categories: Record<string, string> = {
    settlement: '出行结算',
    referral: '推荐奖励审核',
    refund: '退款对账',
    history: '历史更正影响',
    recovery: '协助恢复授权历史',
};
const handling = {
    actionable: '可前往已有流程核查',
    gated: '受限／暂不可处理',
    informational: '历史信息／无处理操作',
};
const states: Record<string, string> = {
    NeedsReview: '需审核',
    Succeeded: '已记录成功',
    Pending: '待处理',
    Processing: '处理中',
    Failed: '已记录失败',
    HistoricalImpact: '历史影响仍需审核',
    Issued: '已签发',
    Consumed: '已使用',
    Invalidated: '已失效',
    Expired: '已到期',
};
export default function Index({
    inbox,
    filters,
    scope_label,
    required_scope,
    coverage,
    referral_gate,
}: {
    inbox: {
        items: Item[];
        pagination: CatalogPage<Item>['pagination'] | null;
    };
    filters: {
        category?: string;
        actionability?: string;
        customer?: string;
        booking?: string;
    };
    scope_label: string | null;
    required_scope: string | null;
    coverage: string;
    referral_gate: { state: string };
}) {
    const category = filters.category ?? 'settlement';
    return (
        <CatalogShell title="运营待核查">
            <p className="text-sm leading-relaxed text-muted-foreground">
                {coverage}
            </p>
            <aside
                aria-label="操作权限说明"
                className="space-y-3 rounded-xl border bg-muted/40 p-4 text-sm leading-relaxed sm:p-5"
            >
                <p>
                    本页仅查看已有证据。打开记录不代表问题已解决，所有操作仍由原业务页面重新核实。
                </p>
                <p>
                    {referral_gate.state === 'review'
                        ? '推荐配置证据缺失，当前记录需要审核。'
                        : '推荐配置状态仅供核查。'}{' '}
                    推荐生产奖励尚未获准启用；本页不能启用或发放奖励。
                </p>
                <p>
                    协助恢复与 Guest
                    身份交接的正式操作尚未启用。临时身份冲突没有持久申请队列；请从客户资料核对，不能合并或认领身份。
                </p>
            </aside>
            <form
                method="get"
                action="/admin/inbox"
                className="flex flex-wrap items-end gap-4 rounded-xl border bg-card p-4"
            >
                <div className="grid w-full gap-2 text-sm font-medium sm:w-auto sm:min-w-56">
                    <label htmlFor="inbox-category">类别</label>
                    <select
                        id="inbox-category"
                        name="category"
                        defaultValue={category}
                        className="min-h-12 w-full rounded-lg border bg-background p-3"
                    >
                        {Object.entries(categories).map(([value, label]) => (
                            <option key={value} value={value}>
                                {label}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="grid w-full gap-2 text-sm font-medium sm:w-auto sm:min-w-56">
                    <label htmlFor="inbox-handling">处理方式</label>
                    <select
                        id="inbox-handling"
                        name="actionability"
                        defaultValue={filters.actionability ?? ''}
                        className="min-h-12 w-full rounded-lg border bg-background p-3"
                    >
                        <option value="">全部方式</option>
                        {Object.entries(handling).map(([value, label]) => (
                            <option key={value} value={value}>
                                {label}
                            </option>
                        ))}
                    </select>
                </div>
                {filters.customer && (
                    <input
                        type="hidden"
                        name="customer"
                        value={filters.customer}
                    />
                )}
                {filters.booking && (
                    <input
                        type="hidden"
                        name="booking"
                        value={filters.booking}
                    />
                )}
                <button className={catalogLink} type="submit">
                    筛选记录
                </button>
                <Link href="/admin/inbox" className={catalogLink}>
                    清除范围
                </Link>
            </form>
            {scope_label && <p>当前范围：{scope_label}</p>}
            <h2 className="text-xl font-semibold">{categories[category]}</h2>
            {required_scope ? (
                <section className={operationCard}>
                    <p>
                        请先从
                        {required_scope === 'booking'
                            ? '预订财务页面的“退款核查记录”'
                            : '客户页面的“历史更正影响”或“协助恢复授权历史”'}
                        进入。本类别不扫描全部历史证据。
                    </p>
                    <Link
                        className={catalogLink}
                        href={
                            required_scope === 'booking'
                                ? '/admin/bookings'
                                : '/admin/customers'
                        }
                    >
                        查找业务记录
                    </Link>
                </section>
            ) : (
                <>
                    {!inbox.items.length && (
                        <p className="rounded border p-5">
                            当前类别及范围没有匹配记录；不表示其他类别或历史问题已经解决。
                        </p>
                    )}
                    <div className="grid gap-4 lg:grid-cols-2">
                        {inbox.items.map((item) => (
                            <article
                                key={item.key}
                                className={`${operationCard} min-w-0 break-words`}
                            >
                                <h3 className="text-lg font-semibold">
                                    {item.title}
                                </h3>
                                <p className="text-sm text-muted-foreground">
                                    {item.record}
                                </p>
                                <p
                                    className={
                                        item.actionability === 'actionable'
                                            ? 'w-fit rounded-md bg-teal-50 px-3 py-1 text-sm font-semibold text-teal-900'
                                            : item.actionability === 'gated'
                                              ? 'w-fit rounded-md bg-amber-50 px-3 py-1 text-sm font-semibold text-amber-900'
                                              : 'w-fit rounded-md bg-muted px-3 py-1 text-sm font-semibold text-muted-foreground'
                                    }
                                >
                                    {handling[item.actionability]}
                                </p>
                                <p>
                                    来源记录状态：
                                    {states[item.source_state] ?? '需核查'}
                                </p>
                                <p className="rounded-lg bg-muted/40 p-3 leading-relaxed">
                                    {item.reason}
                                </p>
                                {item.factual_date && (
                                    <p>事实日期：{item.factual_date}</p>
                                )}
                                <p>
                                    证据时间：
                                    {item.recorded_at ? (
                                        <time dateTime={item.recorded_at.iso}>
                                            {item.recorded_at.label}
                                        </time>
                                    ) : (
                                        '未记录'
                                    )}
                                </p>
                                <Link
                                    className={catalogLink}
                                    href={item.destination}
                                >
                                    查看来源记录
                                </Link>
                            </article>
                        ))}
                    </div>
                    {inbox.pagination && (
                        <CatalogPagination pagination={inbox.pagination} />
                    )}
                </>
            )}
        </CatalogShell>
    );
}
