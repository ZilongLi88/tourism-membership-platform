import { useForm } from '@inertiajs/react';
import { refundStatus } from '@/lib/refund-status';
import { Pagination } from '@/components/admin/customers';
import { MutationPanel, adminInput } from '@/components/admin/mutation-panel';
import {
    RefundShell,
    RefundSource,
    RefundFacts,
} from '@/components/admin/refunds';
import type { RefundItem, RefundPayment } from '@/types/admin-refunds';
import type { CatalogPage } from '@/types/catalog';
type Props = {
    booking: string;
    reference: string;
    refund: RefundItem;
    payment: RefundPayment;
    action: string;
    operation_key: string;
    now: string;
    result: { outcome: string; status: string } | null;
    evidence: CatalogPage<{
        action: string;
        operator: string;
        recorded_at: { label: string };
        evidence: string;
        outcome: string;
        stored_status: string;
    }>;
};
export default function Show(props: Props) {
    const { booking, reference, refund, payment, evidence, result } = props;
    return (
        <RefundShell
            booking={booking}
            reference={reference}
            title="退款执行与核对"
        >
            {result && (
                <section role="status" className="rounded border-2 p-4">
                    <p>
                        本次登记结果：
                        {refundStatus[result.outcome] ?? result.outcome}
                    </p>
                    <p>
                        当前退款记录：
                        {refundStatus[refund.status] ?? refund.status}
                    </p>
                    {result.outcome === 'NeedsReview' && (
                        <p>
                            {refund.status === 'NeedsReview' &&
                            refund.actual !== null
                                ? '实际退款证据已记录，仍需核对。下方显示已保存的事实；本系统不会再次汇款。'
                                : '核对请求已记录。下方显示仍然有效的退款事实；相矛盾的证据不会覆盖已有记录。'}
                        </p>
                    )}
                </section>
            )}
            <RefundFacts refund={refund} />
            <RefundSource payment={payment} />
            <Execution key={refund.id + props.action} {...props} />
            <section className="space-y-3">
                <h2 className="text-xl font-semibold">执行 / 核对登记历史</h2>
                {!evidence.items.length && (
                    <p>尚无执行证据。批准决定本身不代表汇款。</p>
                )}
                {evidence.items.map((e, i) => (
                    <article
                        key={i}
                        className="space-y-2 rounded border p-4 break-words"
                    >
                        <p>
                            {e.action === 'refund.reconciled'
                                ? '补充核对'
                                : '执行登记'}{' '}
                            · {e.recorded_at.label} · 登记人：{e.operator}
                        </p>
                        <p>
                            登记结果：{refundStatus[e.outcome] ?? e.outcome}
                            ；当时记录：
                            {refundStatus[e.stored_status] ?? e.stored_status}
                        </p>
                        <p>核实说明：{e.evidence}</p>
                    </article>
                ))}
                <Pagination pagination={evidence.pagination} />
            </section>
        </RefundShell>
    );
}
function Execution({
    booking,
    reference,
    refund,
    action,
    operation_key,
    now,
}: Props) {
    const form = useForm({
        operation_key,
        status: '',
        amount: refund.actual ?? '',
        bank_transaction: refund.reference ?? '',
        executed_at: refund.execution_instant ?? '',
        evidence: '',
    });
    const title =
        action === 'reconcile' ? '登记退款核对结果' : '记录退款执行情况';
    return (
        <MutationPanel
            title={title}
            description={
                '预订 ' +
                reference +
                '，旅客 ' +
                refund.traveler +
                '，原批准 NZD $' +
                refund.authorized +
                '；本次实际金额 ' +
                (form.data.amount || '未知') +
                '。只登记已核实的外部情况，本系统不会汇款。'
            }
            processing={form.processing}
            errors={form.errors}
            onSend={() =>
                form.post(
                    '/admin/bookings/' +
                        booking +
                        '/refunds/' +
                        refund.id +
                        '/' +
                        action,
                    {
                        preserveScroll: true,
                        onSuccess: (page) => {
                            const next = page.props as unknown as Props;
                            form.setData({
                                operation_key: next.operation_key,
                                status: '',
                                amount: next.refund.actual ?? '',
                                bank_transaction: next.refund.reference ?? '',
                                executed_at:
                                    next.refund.execution_instant ?? '',
                                evidence: '',
                            });
                        },
                    },
                )
            }
        >
            <p>
                批准金额不可修改。实际金额与批准不同会进入核对；已记录的实际金额、时间、交易标识不可覆盖。这里不安排第二次转账，也不释放退款预留。
            </p>
            <label className="block">
                已核实的执行情况
                <select
                    required
                    className={adminInput}
                    value={form.data.status}
                    onChange={(e) => form.setData('status', e.target.value)}
                >
                    <option value="">请选择</option>
                    <option value="Succeeded">已核实汇出</option>
                    <option value="Failed">已核实未成功</option>
                    <option value="NeedsReview">尚需核对</option>
                </select>
            </label>
            <label className="block">
                实际退款金额（NZD，未知则留空）
                <input
                    required={form.data.status === 'Succeeded'}
                    inputMode="decimal"
                    className={adminInput}
                    value={form.data.amount}
                    onChange={(e) => form.setData('amount', e.target.value)}
                />
            </label>
            <label className="block">
                退款银行交易标识
                <input
                    required={form.data.status === 'Succeeded'}
                    maxLength={100}
                    className={adminInput}
                    value={form.data.bank_transaction}
                    onChange={(e) =>
                        form.setData('bank_transaction', e.target.value)
                    }
                />
            </label>
            <p>
                填写真实银行流水标识（必要时包含账户），不可用普通备注或随机值代替。
            </p>
            <label className="block">
                实际汇出时间（含时区，未知则留空）
                <input
                    required={form.data.status === 'Succeeded'}
                    className={adminInput}
                    value={form.data.executed_at}
                    onChange={(e) =>
                        form.setData('executed_at', e.target.value)
                    }
                />
            </label>
            <p className="break-words">
                请按证据填写，不早于批准时间，不晚于现在。奥克兰当前时间示例：
                {now}。支持精确到微秒的时间；不要截断证据精度。
            </p>
            <label className="block">
                执行核实说明
                <textarea
                    required
                    maxLength={2000}
                    className={adminInput}
                    value={form.data.evidence}
                    onChange={(e) => form.setData('evidence', e.target.value)}
                />
            </label>
        </MutationPanel>
    );
}
