import { useForm } from '@inertiajs/react';
import { CustomerShell } from '@/components/admin/customers';
import { MutationPanel, adminInput } from '@/components/admin/mutation-panel';
import { Button } from '@/components/ui/button';
import type { AdminCustomer } from '@/types/admin-customers';
import type { HistoricalFactInput } from '@/types/admin-membership';
const emptyFact = (): HistoricalFactInput => ({
    source_namespace: '',
    record_id: '',
    travel_date: '',
    source_type: 'historical_import',
    evidence: '',
    participant_id: '',
});
export default function Import({
    customer,
    operation_key,
}: {
    customer: AdminCustomer;
    operation_key: string;
}) {
    const form = useForm({ operation_key, reason: '', facts: [emptyFact()] });
    function field(
        index: number,
        key: keyof HistoricalFactInput,
        value: string,
    ) {
        form.setData(
            'facts',
            form.data.facts.map((f, i) =>
                i === index ? { ...f, [key]: value } : f,
            ),
        );
    }
    return (
        <CustomerShell
            title="核实历史出行导入"
            customer={customer}
            readOnly={false}
        >
            <MutationPanel
                title="导入核实记录"
                description={`确认向 ${customer.name} 导入 ${form.data.facts.length} 条已核实记录。原因：${form.data.reason}。会重新评估当前会员，不重写或补发历史奖励。`}
                processing={form.processing}
                errors={form.errors}
                onSend={() =>
                    form.post(`/admin/customers/${customer.id}/history/import`)
                }
            >
                <p>
                    先核实原始资料。每条记录保留原始来源与记录编号；最多 500
                    条。不会修改订单完成状态。
                </p>
                {form.data.facts.map((f, i) => (
                    <fieldset className="space-y-3 rounded border p-4" key={i}>
                        <legend>记录 {i + 1}</legend>
                        <div className="grid gap-4 sm:grid-cols-2">
                            {(
                                [
                                    'source_namespace',
                                    'record_id',
                                    'travel_date',
                                    'participant_id',
                                ] as const
                            ).map((k) => (
                                <label key={k}>
                                    {
                                        {
                                            source_namespace: '来源档案名称',
                                            record_id: '原始记录编号',
                                            travel_date: '出行日期',
                                            participant_id:
                                                '同客户参团记录编号（选填）',
                                        }[k]
                                    }
                                    <input
                                        className={adminInput}
                                        required={k !== 'participant_id'}
                                        type={
                                            k === 'travel_date'
                                                ? 'date'
                                                : 'text'
                                        }
                                        value={f[k]}
                                        onChange={(e) =>
                                            field(i, k, e.target.value)
                                        }
                                    />
                                </label>
                            ))}
                        </div>
                        <label className="block">
                            来源类型
                            <select
                                className={adminInput}
                                value={f.source_type}
                                onChange={(e) =>
                                    field(i, 'source_type', e.target.value)
                                }
                            >
                                <option value="historical_import">
                                    历史档案导入
                                </option>
                                <option value="manual_verified_history">
                                    人工核实历史
                                </option>
                            </select>
                        </label>
                        <label className="block">
                            核实依据
                            <textarea
                                required
                                className={adminInput}
                                value={f.evidence}
                                onChange={(e) =>
                                    field(i, 'evidence', e.target.value)
                                }
                            />
                        </label>
                        {form.data.facts.length > 1 && (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() =>
                                    form.setData(
                                        'facts',
                                        form.data.facts.filter(
                                            (_, j) => j !== i,
                                        ),
                                    )
                                }
                            >
                                移除此待导入记录
                            </Button>
                        )}
                    </fieldset>
                ))}
                <Button
                    type="button"
                    variant="outline"
                    disabled={form.data.facts.length >= 500}
                    onClick={() =>
                        form.setData('facts', [...form.data.facts, emptyFact()])
                    }
                >
                    添加一条记录
                </Button>
                <label className="block">
                    本次导入原因
                    <textarea
                        required
                        className={adminInput}
                        value={form.data.reason}
                        onChange={(e) => form.setData('reason', e.target.value)}
                    />
                </label>
            </MutationPanel>
        </CustomerShell>
    );
}
