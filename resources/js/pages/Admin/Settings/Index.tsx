import { operationTable } from '@/components/admin/operations-presentation';
import {
    settingDisplay,
    settingInput,
} from '@/components/admin/pricing-setting-format';
import { VipDiscountSettings } from '@/components/admin/vip-discount-settings';
import { useForm } from '@inertiajs/react';
import { CustomerShell, Pagination } from '@/components/admin/customers';
import { MutationPanel, adminInput } from '@/components/admin/mutation-panel';
import type { SettingsProps } from '@/types/admin-membership';
export default function Settings({
    vip,
    current,
    versions,
    operation_key,
}: SettingsProps) {
    const currentDisplay = current
        ? settingDisplay(current.value, 'sun')
        : null;
    const form = useForm({
        operation_key,
        value: currentDisplay?.legacy ? '' : (currentDisplay?.text ?? '1.00'),
        reason: '',
    });
    return (
        <CustomerShell title="系统设置" readOnly={false}>
            <nav aria-label="设置分类" className="flex flex-wrap gap-3">
                <a
                    className="rounded-lg border px-4 py-3 text-sm font-medium text-primary hover:bg-accent"
                    href="#vip-discount"
                >
                    VIP 团费折扣
                </a>
                <a
                    className="rounded-lg border px-4 py-3 text-sm font-medium text-primary hover:bg-accent"
                    href="#sun-value"
                >
                    小太阳单位值
                </a>
            </nav>
            <VipDiscountSettings key={vip.operation_key} settings={vip} />
            <section
                id="sun-value"
                aria-label="小太阳单位值"
                className="scroll-mt-6 space-y-5 rounded-xl border bg-card p-4 sm:p-6"
            >
                <div className="space-y-3">
                    <h2 className="text-xl font-semibold">小太阳 NZD 单位值</h2>
                    {current ? (
                        <p>
                            当前值 NZ${currentDisplay?.text} · 版本{' '}
                            {current.version} · 生效{' '}
                            {current.effective_from.label}
                        </p>
                    ) : (
                        <p role="status">
                            尚未配置生效值。初始版本必须为 NZ$1.00。
                        </p>
                    )}
                    {currentDisplay?.legacy && (
                        <p role="status">
                            当前历史值超出现行精度或范围，按原值保留显示，不作舍入。新增版本请输入符合新规则的值。
                        </p>
                    )}
                    <p>
                        每次保存产生新版本，生效时间由服务器确定。不会修改已有价格或账本，也不会开放小太阳消费。
                    </p>
                </div>
                <MutationPanel
                    title="新增单位值版本"
                    description={`确认将当前小太阳 NZD 单位值新增为 NZ$${settingInput(form.data.value, 'sun')}。保留全部旧版本；原因：${form.data.reason}`}
                    processing={form.processing}
                    errors={form.errors}
                    onSend={() =>
                        form.post('/admin/settings/sun-value', {
                            preserveScroll: true,
                            onSuccess: (page) => {
                                form.setData(
                                    'operation_key',
                                    page.props.operation_key as string,
                                );
                                form.setData('reason', '');
                            },
                        })
                    }
                >
                    <label className="block space-y-2 text-sm font-medium">
                        单位值
                        <input
                            required
                            inputMode="decimal"
                            pattern="[0-9]+([.][0-9]{1,2})?"
                            title="NZ$0.01 至 NZ$10.00，最多两位小数"
                            onBlur={() =>
                                form.setData(
                                    'value',
                                    settingInput(form.data.value, 'sun'),
                                )
                            }
                            className={adminInput}
                            value={form.data.value}
                            onChange={(e) =>
                                form.setData('value', e.target.value)
                            }
                        />
                    </label>
                    <p>
                        NZ$0.01 至 NZ$10.00（含），最多两位小数。初始值为
                        NZ$1.00。
                    </p>
                    <label className="block space-y-2 text-sm font-medium">
                        变更原因
                        <textarea
                            required
                            className={adminInput}
                            value={form.data.reason}
                            onChange={(e) =>
                                form.setData('reason', e.target.value)
                            }
                        />
                    </label>
                </MutationPanel>
                <div className="overflow-x-auto rounded-xl border bg-card">
                    <table className={operationTable}>
                        <caption className="p-4 text-left font-semibold">
                            单位值版本历史
                        </caption>
                        <thead>
                            <tr>
                                {[
                                    '版本',
                                    '值',
                                    '生效时间（奥克兰）',
                                    '原因',
                                ].map((t) => (
                                    <th className="p-4" key={t}>
                                        {t}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {versions.items.map((v) => (
                                <tr className="border-t" key={v.id}>
                                    <td className="md:p-4">
                                        <span
                                            aria-hidden="true"
                                            className="mb-1 block text-xs text-muted-foreground md:hidden"
                                        >
                                            版本
                                        </span>
                                        {v.version}
                                    </td>
                                    <td className="font-semibold tabular-nums md:p-4">
                                        <span
                                            aria-hidden="true"
                                            className="mb-1 block text-xs font-normal text-muted-foreground md:hidden"
                                        >
                                            单位值
                                        </span>
                                        NZ${settingDisplay(v.value, 'sun').text}
                                        {settingDisplay(v.value, 'sun')
                                            .legacy && '（历史原值）'}
                                    </td>
                                    <td className="md:p-4">
                                        <span
                                            aria-hidden="true"
                                            className="mb-1 block text-xs text-muted-foreground md:hidden"
                                        >
                                            生效时间（奥克兰）
                                        </span>
                                        {v.effective_from.label}
                                    </td>
                                    <td className="md:p-4">
                                        <span
                                            aria-hidden="true"
                                            className="mb-1 block text-xs text-muted-foreground md:hidden"
                                        >
                                            原因
                                        </span>
                                        {v.reason}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <Pagination pagination={versions.pagination} />
            </section>
        </CustomerShell>
    );
}
