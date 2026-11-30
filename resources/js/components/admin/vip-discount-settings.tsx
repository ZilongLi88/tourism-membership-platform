import { operationTable } from '@/components/admin/operations-presentation';
import { settingDisplay, settingInput } from './pricing-setting-format';
import { useForm } from '@inertiajs/react';
import { Pagination } from '@/components/admin/customers';
import { MutationPanel, adminInput } from '@/components/admin/mutation-panel';
import type { VipSettings } from '@/types/admin-membership';

export function VipDiscountSettings({ settings }: { settings: VipSettings }) {
    const initial = !settings.has_versions;
    const currentDisplay = settings.current
        ? settingDisplay(settings.current.value, 'vip')
        : null;
    const form = useForm({
        operation_key: settings.operation_key,
        mode: initial ? 'initialize' : 'update',
        value: currentDisplay?.legacy ? '' : (currentDisplay?.text ?? '10.0'),
        reason: '',
        confirmed: true,
    });
    return (
        <section
            id="vip-discount"
            aria-label="VIP 团费折扣"
            className="scroll-mt-6 space-y-4 rounded-xl border bg-card p-4 sm:p-6"
        >
            <h2 className="text-xl font-semibold">VIP 团费折扣</h2>
            {settings.current ? (
                <p>
                    当前折扣 {currentDisplay?.text}% · 版本{' '}
                    {settings.current.version} · 生效时间（奥克兰）
                    {settings.current.effective_from.label} · 授权操作员：
                    {settings.current.operator_name}
                </p>
            ) : (
                <p role="status">
                    尚未配置生效折扣，无法核算价格。
                    {initial
                        ? '请明确确认初始化为 10.0%。'
                        : '已有版本记录，请核对生效时间。'}
                </p>
            )}
            {currentDisplay?.legacy && (
                <p role="status">
                    当前历史值超出现行精度或范围，按原值保留显示，不作舍入。新增版本请输入符合新规则的值。
                </p>
            )}
            <p>
                全局适用于所有班次，仅优惠团费，不优惠门票或船／渡轮费。10.0%
                表示团费减免 10.0%（九折）。
            </p>
            <p>
                保存后由服务器记录生效时间，仅影响后续价格核算；已有预订价格保持不变。尚未提交的旧报价必须重新核算。
            </p>
            <MutationPanel
                title={initial ? '初始化 VIP 折扣' : '新增 VIP 折扣版本'}
                description={`确认将全局 VIP 团费折扣设置为 ${settingInput(form.data.value, 'vip')}%。原因：${form.data.reason}。保留全部历史版本和已有预订价格。`}
                processing={form.processing}
                errors={form.errors}
                onSend={() =>
                    form.post('/admin/settings/vip-discount', {
                        preserveScroll: true,
                    })
                }
            >
                <label className="block space-y-2 text-sm font-medium">
                    团费折扣百分比（%）
                    <input
                        required
                        readOnly={initial}
                        inputMode="decimal"
                        pattern="[0-9]+([.][0-9])?"
                        title="0 至 100，最多一位小数"
                        onBlur={() =>
                            form.setData(
                                'value',
                                settingInput(form.data.value, 'vip'),
                            )
                        }
                        className={adminInput}
                        value={form.data.value}
                        onChange={(e) => form.setData('value', e.target.value)}
                    />
                </label>
                <p>0 至 100，最多一位小数。初始设置为 10.0%。</p>
                <label className="block space-y-2 text-sm font-medium">
                    VIP 折扣变更原因
                    <textarea
                        required
                        maxLength={2000}
                        className={adminInput}
                        value={form.data.reason}
                        onChange={(e) => form.setData('reason', e.target.value)}
                    />
                </label>
            </MutationPanel>
            <div className="overflow-x-auto rounded-xl border bg-card">
                <table className={operationTable}>
                    <caption className="p-4 text-left font-semibold">
                        VIP 折扣版本历史
                    </caption>
                    <thead>
                        <tr>
                            {[
                                '版本',
                                '折扣',
                                '生效时间（奥克兰）',
                                '授权操作员',
                                '原因',
                            ].map((label) => (
                                <th key={label} className="p-4">
                                    {label}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {settings.versions.items.map((v) => (
                            <tr key={v.id}>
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
                                        折扣
                                    </span>
                                    {settingDisplay(v.value, 'vip').text}%
                                    {settingDisplay(v.value, 'vip').legacy &&
                                        '（历史原值）'}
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
                                        授权操作员
                                    </span>
                                    {v.operator_name}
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
            <Pagination pagination={settings.versions.pagination} />
        </section>
    );
}
