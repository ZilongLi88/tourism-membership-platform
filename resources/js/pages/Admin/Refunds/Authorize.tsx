import { useForm } from '@inertiajs/react';
import { MutationPanel, adminInput } from '@/components/admin/mutation-panel';
import { RefundShell, RefundSource } from '@/components/admin/refunds';
import type { RefundPayment } from '@/types/admin-refunds';
export default function Authorize({
    booking,
    reference,
    payment,
    participant,
    operation_key,
}: {
    booking: string;
    reference: string;
    payment: RefundPayment;
    participant: { id: string; name: string; price: string };
    operation_key: string | null;
}) {
    const form = useForm({
        operation_key: operation_key ?? '',
        amount: '',
        decision_reference: '',
        reason: '',
        evidence: '',
    });
    return (
        <RefundShell
            booking={booking}
            reference={reference}
            title="批准现金退款"
        >
            <RefundSource payment={payment} />
            <p>
                关联旅客：{participant.name} · 原始价格 NZD ${participant.price}
                （保持不变）
            </p>
            {!operation_key ? (
                <p role="alert">尚无可核实的取消证据，请先由工作人员核对。</p>
            ) : (
                <MutationPanel
                    title="批准退款"
                    description={
                        '预订 ' +
                        reference +
                        '，旅客 ' +
                        participant.name +
                        '，批准 NZD $' +
                        form.data.amount +
                        '。这只是退款决定，会预留原收款的退款额度，不表示钱已汇出。'
                    }
                    processing={form.processing}
                    errors={form.errors}
                    onSend={() =>
                        form.post(
                            '/admin/bookings/' +
                                booking +
                                '/payments/' +
                                payment.id +
                                '/participants/' +
                                participant.id +
                                '/refund',
                        )
                    }
                >
                    <p>
                        仅适用于符合出发前取消规则的旅客。金额由工作人员明确批准，不按当前行程价格或比例自动推算。
                    </p>
                    <label className="block">
                        批准金额（NZD，可为零）
                        <input
                            required
                            inputMode="decimal"
                            className={adminInput}
                            value={form.data.amount}
                            onChange={(e) =>
                                form.setData('amount', e.target.value)
                            }
                        />
                    </label>
                    <label className="block">
                        退款决定编号
                        <input
                            required
                            maxLength={100}
                            className={adminInput}
                            value={form.data.decision_reference}
                            onChange={(e) =>
                                form.setData(
                                    'decision_reference',
                                    e.target.value,
                                )
                            }
                        />
                    </label>
                    <p>
                        填写可核实的内部决定编号。同一决定重试使用同一编号；不得另取编号重复批准。
                    </p>
                    <label className="block">
                        退款原因
                        <textarea
                            required
                            maxLength={2000}
                            className={adminInput}
                            value={form.data.reason}
                            onChange={(e) =>
                                form.setData('reason', e.target.value)
                            }
                        />
                    </label>
                    <label className="block">
                        原始收款与取消来源核实说明
                        <textarea
                            required
                            maxLength={2000}
                            className={adminInput}
                            value={form.data.evidence}
                            onChange={(e) =>
                                form.setData('evidence', e.target.value)
                            }
                        />
                    </label>
                </MutationPanel>
            )}
        </RefundShell>
    );
}
