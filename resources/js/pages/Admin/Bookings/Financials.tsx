import { Link, useForm } from '@inertiajs/react';
import { CatalogShell, catalogLink } from '@/components/admin/catalog';
import { Pagination } from '@/components/admin/customers';
import { MutationPanel, adminInput } from '@/components/admin/mutation-panel';
import { refundStatus } from '@/lib/refund-status';
import { bookingStatus } from '@/lib/booking-status';
import type { CatalogPage } from '@/types/catalog';

type Payment = {
    id: string;
    amount: string;
    currency: string;
    method: string | null;
    reference: string | null;
    payer: string;
    operator: string;
    received_at: { label: string };
    recorded_at: { label: string };
};
type Props = {
    booking: {
        id: string;
        reference: string;
        status: string;
        booker: string;
        tour: string;
        departure_status: string;
    };
    summary: {
        gross_total: string;
        cash_received: string;
        cash_refunded: string;
        net_cash_received: string;
        outstanding: string;
        overpaid: string;
        state: string;
        quote_coverage: string;
        receipt_count: number;
        refund_reserved: string;
        refund_statuses: Record<string, number>;
    };
    history: CatalogPage<Payment>;
    recorded_receipt: {
        amount: string;
        payer: string;
        reference: string;
        received_at: { label: string };
    } | null;
    operation_key: string;
    received_at_default: string;
};
export default function Financials({
    booking: b,
    summary: s,
    history,
    operation_key,
    received_at_default,
    recorded_receipt,
}: Props) {
    return (
        <CatalogShell title="预订财务明细">
            <Link
                className={catalogLink}
                href={`/admin/inbox?category=refund&booking=${b.id}`}
            >
                退款核查记录
            </Link>
            {recorded_receipt && (
                <section
                    role="status"
                    className="space-y-2 rounded-lg border-2 p-5 break-words"
                >
                    <h2 className="text-xl font-semibold">已记录核实收款</h2>
                    <p>
                        NZD ${recorded_receipt.amount} ·{' '}
                        {recorded_receipt.payer}
                    </p>
                    <p>实际到账：{recorded_receipt.received_at.label}</p>
                    <p>银行交易标识：{recorded_receipt.reference}</p>
                </section>
            )}
            <Link href={'/admin/bookings/' + b.id} className={catalogLink}>
                返回预订详情
            </Link>
            <section className="space-y-3 rounded-lg border p-5">
                <h2 className="text-xl font-semibold">{b.tour}</h2>
                <p className="break-all">
                    {b.reference} · 预订人：{b.booker} ·{' '}
                    {bookingStatus[b.status] ?? b.status}
                </p>
                {(b.status === 'Cancelled' ||
                    b.departure_status === 'Cancelled') && (
                    <p className="rounded border-2 p-3 font-semibold">
                        预订或班次已取消。收款历史仍然保留；记录收款不会恢复预订，也不会自动退款。
                    </p>
                )}
            </section>
            <section
                className="space-y-4 rounded-lg border p-5"
                aria-label="财务汇总"
            >
                <h2 className="text-xl font-semibold">财务汇总（NZD）</h2>
                <p>
                    收款记录：
                    {s.state === 'Recorded' ? '已有收款记录' : '尚无收款记录'}
                </p>
                <p>
                    按报名时价格比较：
                    {s.quote_coverage === 'Covered'
                        ? '已覆盖报名总额'
                        : s.quote_coverage === 'PartlyCovered'
                          ? '部分覆盖报名总额'
                          : '尚未覆盖报名总额'}
                </p>
                <dl className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    {[
                        ['报名时总额（不可修改）', s.gross_total],
                        ['累计实际收款', s.cash_received],
                        ['已记录实际退款', s.cash_refunded],
                        ['净收款', s.net_cash_received],
                        ['尚未覆盖的差额', s.outstanding],
                        ['超过报名总额', s.overpaid],
                        ['尚待处理的退款预留', s.refund_reserved],
                    ].map(([label, value]) => (
                        <div key={label}>
                            <dt>{label}</dt>
                            <dd className="text-xl font-semibold">${value}</dd>
                        </div>
                    ))}
                </dl>
                <p>
                    差额仅对比历史报名价格，不代表债务、可用余额或应退金额。取消旅客仍计入原始总额。退款预留不扣减净收款；待核查退款可能需要进一步核对。
                </p>
                {Object.entries(s.refund_statuses).map(([status, count]) => (
                    <p key={status}>
                        退款记录 {refundStatus[status] ?? status}：{count}
                    </p>
                ))}
            </section>
            <Link
                className={catalogLink}
                href={'/admin/bookings/' + b.id + '/refunds'}
            >
                退款决定与执行记录
            </Link>
            <section className="space-y-4" aria-label="收款历史">
                <h2 className="text-xl font-semibold">
                    收款历史（{s.receipt_count} 笔）
                </h2>
                {!history.items.length && <p>暂无收款记录。</p>}
                {history.items.map((p, i) => (
                    <article
                        key={i}
                        className="space-y-2 rounded border p-4 break-words"
                    >
                        <h3 className="text-lg font-semibold">
                            {p.currency} ${p.amount} · {p.payer}
                        </h3>
                        <p>
                            方式：
                            {p.method === 'bank_transfer'
                                ? '银行转账'
                                : (p.method ?? '未记录')}
                        </p>
                        <p>银行交易标识：{p.reference ?? '未记录'}</p>
                        <Link
                            className={catalogLink}
                            href={
                                '/admin/bookings/' +
                                b.id +
                                '/payments/' +
                                p.id +
                                '/refunds'
                            }
                        >
                            从此收款申请退款
                        </Link>
                        <p>实际到账：{p.received_at.label}</p>
                        <p>
                            登记：{p.recorded_at.label} · {p.operator}
                        </p>
                    </article>
                ))}
                <Pagination pagination={history.pagination} />
            </section>
            <RecordPayment
                key={b.id}
                booking={b.id}
                reference={b.reference}
                operationKey={operation_key}
                receivedAt={received_at_default}
            />
        </CatalogShell>
    );
}
function RecordPayment({
    booking,
    operationKey,
    reference,
    receivedAt,
}: {
    booking: string;
    operationKey: string;
    reference: string;
    receivedAt: string;
}) {
    const form = useForm({
        operation_key: operationKey,
        amount: '',
        payer: '',
        bank_transaction: '',
        bank_reference: '',
        evidence: '',
        received_at: receivedAt,
    });
    return (
        <MutationPanel
            title="记录已核实收款"
            description={
                '预订 ' +
                reference +
                '；付款人：' +
                form.data.payer +
                '；到账金额 NZD $' +
                form.data.amount +
                '；实际到账：' +
                form.data.received_at +
                '；银行交易标识：' +
                form.data.bank_transaction +
                '。请确认已实际到账且证据已核实。此操作只登记收款，不会向客户扣款。记录不可直接修改或删除。'
            }
            processing={form.processing}
            errors={form.errors}
            onSend={() =>
                form.post('/admin/bookings/' + booking + '/payments', {
                    preserveScroll: true,
                    onSuccess: (page) => {
                        const updated = page.props as unknown as Props;
                        form.setData({
                            operation_key: updated.operation_key,
                            amount: '',
                            payer: '',
                            bank_transaction: '',
                            bank_reference: '',
                            evidence: '',
                            received_at: updated.received_at_default,
                        });
                    },
                })
            }
        >
            <p>
                只登记真实、已核实的银行转账。可分多次记录实际收款；超出报名总额的款项也按事实保留，不建立余额钱包。
            </p>
            <label className="block">
                到账金额（NZD）
                <input
                    required
                    inputMode="decimal"
                    className={adminInput}
                    value={form.data.amount}
                    onChange={(e) => form.setData('amount', e.target.value)}
                />
            </label>
            <label className="block">
                付款人说明
                <input
                    required
                    maxLength={500}
                    className={adminInput}
                    value={form.data.payer}
                    onChange={(e) => form.setData('payer', e.target.value)}
                />
            </label>
            <label className="block">
                银行交易标识
                <input
                    required
                    maxLength={100}
                    className={adminInput}
                    value={form.data.bank_transaction}
                    onChange={(e) =>
                        form.setData('bank_transaction', e.target.value)
                    }
                />
            </label>
            <p>
                填写可核实的银行流水唯一标识（必要时含收款账户标识）。同一笔流水重试必须使用同一标识，不要用随机值或普通转账备注代替。
            </p>
            <label className="block">
                转账备注（可选）
                <input
                    maxLength={500}
                    className={adminInput}
                    value={form.data.bank_reference}
                    onChange={(e) =>
                        form.setData('bank_reference', e.target.value)
                    }
                />
            </label>
            <p>转账备注可以重复，作为核实证据保存，不用它判断是否重复收款。</p>
            <label className="block">
                实际到账时间（含时区）
                <input
                    required
                    className={adminInput}
                    value={form.data.received_at}
                    onChange={(e) =>
                        form.setData('received_at', e.target.value)
                    }
                    aria-describedby="payment-time-help"
                />
            </label>
            <p id="payment-time-help">
                格式：2026-10-12T14:30:00+13:00。奥克兰夏令时 +13:00，标准时间
                +12:00；按银行记录填写，登记时间由系统另行记录。
            </p>
            <label className="block">
                核实说明
                <textarea
                    required
                    maxLength={1500}
                    className={adminInput}
                    value={form.data.evidence}
                    onChange={(e) => form.setData('evidence', e.target.value)}
                />
            </label>
        </MutationPanel>
    );
}
