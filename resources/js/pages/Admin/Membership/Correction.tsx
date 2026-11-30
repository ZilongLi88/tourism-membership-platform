import { useForm } from '@inertiajs/react';
import { CustomerShell } from '@/components/admin/customers';
import { MutationPanel, adminInput } from '@/components/admin/mutation-panel';
import type { AdminCustomer } from '@/types/admin-customers';
import type { CorrectionFact } from '@/types/admin-membership';
export default function Correction({
    customer,
    fact,
    operation_key,
}: {
    customer: AdminCustomer;
    fact: CorrectionFact;
    operation_key: string;
}) {
    const form = useForm({
        operation_key,
        travel_date: fact.travel_date,
        participant_id: fact.participant_id ?? '',
        validity_status: fact.validity_status,
        evidence: fact.evidence ?? '',
        reason: '',
    });
    return (
        <CustomerShell
            title="核实出行事实更正"
            customer={customer}
            readOnly={false}
        >
            <section className="space-y-2 rounded border p-5">
                <h2 className="text-xl font-semibold">原始来源（保留）</h2>
                <p>
                    {fact.source_type} · {fact.source_reference}
                </p>
                <p>
                    当前事实：{fact.travel_date} · {fact.validity_status}
                </p>
                <p>
                    仅更正核实后的日期、关联参团记录、有效性和依据。不能改写已入账财务、奖励或订单完成记录。受影响历史可能需要另行审核。
                </p>
            </section>
            <MutationPanel
                title="保存核实更正"
                description={`客户 ${customer.name}；日期 ${fact.travel_date} → ${form.data.travel_date}；状态 ${fact.validity_status} → ${form.data.validity_status}；原因：${form.data.reason}。保留原始来源和更正审计。`}
                processing={form.processing}
                errors={form.errors}
                onSend={() =>
                    form.patch(
                        `/admin/customers/${customer.id}/history/${fact.id}`,
                        {
                            preserveScroll: true,
                            onSuccess: (page) => {
                                form.setData(
                                    'operation_key',
                                    page.props.operation_key as string,
                                );
                                form.setData('reason', '');
                            },
                        },
                    )
                }
            >
                <label className="block">
                    更正后的出行日期
                    <input
                        required
                        type="date"
                        className={adminInput}
                        value={form.data.travel_date}
                        onChange={(e) =>
                            form.setData('travel_date', e.target.value)
                        }
                    />
                </label>
                <label className="block">
                    同客户参团记录编号（选填）
                    <input
                        className={adminInput}
                        value={form.data.participant_id}
                        onChange={(e) =>
                            form.setData('participant_id', e.target.value)
                        }
                    />
                </label>
                <label className="block">
                    有效性
                    <select
                        className={adminInput}
                        value={form.data.validity_status}
                        onChange={(e) =>
                            form.setData(
                                'validity_status',
                                e.target.value as 'Valid' | 'Invalid',
                            )
                        }
                    >
                        <option value="Valid">有效</option>
                        <option value="Invalid">无效</option>
                    </select>
                </label>
                <label className="block">
                    核实依据
                    <textarea
                        required
                        className={adminInput}
                        value={form.data.evidence}
                        onChange={(e) =>
                            form.setData('evidence', e.target.value)
                        }
                    />
                </label>
                <label className="block">
                    更正原因
                    <textarea
                        required
                        className={adminInput}
                        value={form.data.reason}
                        onChange={(e) => form.setData('reason', e.target.value)}
                    />
                </label>
            </MutationPanel>
            <section className="space-y-4">
                <h2 className="text-xl font-semibold">最近 20 条更正审计</h2>
                {fact.corrections.map((c, i) => (
                    <article className="rounded border p-5" key={i}>
                        <p>
                            {c.at.label} · {c.reason}
                        </p>
                        <p>
                            {c.before.travel_date} / {c.before.validity_status}{' '}
                            → {c.after.travel_date} / {c.after.validity_status}
                        </p>
                        <p>
                            {c.requires_review
                                ? '相关历史需要另行审核；已有账务与奖励未重写。'
                                : '没有检测到需要后续审核的关联历史。'}
                        </p>
                    </article>
                ))}
            </section>
        </CustomerShell>
    );
}
