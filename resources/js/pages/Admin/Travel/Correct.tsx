import { Link, useForm } from '@inertiajs/react';
import { CatalogShell, catalogLink } from '@/components/admin/catalog';
import { MutationPanel, adminInput } from '@/components/admin/mutation-panel';
export default function Correct({
    departure,
    participant,
    fact,
    operation_key,
}: {
    departure: string;
    participant: string;
    fact: { id: string; date: string; validity: string };
    operation_key: string;
}) {
    const form = useForm({
        operation_key,
        date: fact.date,
        validity: fact.validity,
        evidence: '',
        reason: '',
    });
    return (
        <CatalogShell title="核对出行事实更正">
            <Link
                className={catalogLink}
                href={`/admin/departures/${departure}/travel`}
            >
                返回出行记录
            </Link>
            <p>
                仅更正此旅客的实际日期或有效性。保留原有奖励和价格历史；有关后续影响需要人工核对，不会自动重算。
            </p>
            <MutationPanel
                title="保存事实更正"
                description="请确认依据。更正可能使记录需要进一步核对。"
                processing={form.processing}
                errors={form.errors}
                onSend={() =>
                    form.post(
                        `/admin/departures/${departure}/travel/participants/${participant}/facts/${fact.id}`,
                    )
                }
            >
                <label className="block">
                    实际日期
                    <input
                        type="date"
                        required
                        className={adminInput}
                        value={form.data.date}
                        onChange={(e) => form.setData('date', e.target.value)}
                    />
                </label>
                <label className="block">
                    有效性
                    <select
                        className={adminInput}
                        value={form.data.validity}
                        onChange={(e) =>
                            form.setData('validity', e.target.value)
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
                        maxLength={2000}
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
                        maxLength={2000}
                        className={adminInput}
                        value={form.data.reason}
                        onChange={(e) => form.setData('reason', e.target.value)}
                    />
                </label>
            </MutationPanel>
        </CatalogShell>
    );
}
