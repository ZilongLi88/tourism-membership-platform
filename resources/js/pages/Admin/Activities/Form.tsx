import { Link, useForm } from '@inertiajs/react';
import { ActivityShell } from '@/components/admin/activities';
import { operationLink as catalogLink } from '@/components/admin/operations-presentation';
import { MutationPanel, adminInput } from '@/components/admin/mutation-panel';
import type { AdminActivity, ActivityCustomer } from '@/types/admin-activities';
const titles: Record<string, string> = {
    create: '创建活动',
    amend: '保存活动修改',
    publish: '发布活动',
    archive: '归档活动',
    confirm: '确认客户报名',
    cancel: '取消报名',
};
export default function Form({
    action,
    activity: a,
    customer,
    registration_id,
    operation_key,
}: {
    action: string;
    activity: AdminActivity | null;
    customer: ActivityCustomer | null;
    registration_id: string | null;
    operation_key: string;
}) {
    const catalog = ['create', 'amend'].includes(action);
    const reason = ['amend', 'archive', 'cancel'].includes(action);
    const form = useForm({
        operation_key,
        title: a?.title ?? '',
        description: a?.description ?? '',
        location: a?.location ?? '',
        capacity: a?.capacity.toString() ?? '0',
        starts_at: a?.starts_at.iso.slice(0, 16) ?? '',
        ends_at: a?.ends_at?.iso.slice(0, 16) ?? '',
        reason: '',
    });
    const base = a ? `/admin/activities/${a.id}` : '/admin/activities';
    function send() {
        form.transform((d) => ({
            operation_key: d.operation_key,
            ...(catalog
                ? {
                      title: d.title,
                      description: d.description || null,
                      location: d.location || null,
                      capacity: d.capacity,
                      starts_at: d.starts_at,
                      ends_at: d.ends_at || null,
                  }
                : {}),
            ...(reason ? { reason: d.reason } : {}),
        }));
        form.post(
            action === 'create'
                ? base
                : action === 'confirm'
                  ? `${base}/customers/${customer!.id}/confirm`
                  : action === 'cancel'
                    ? `${base}/registrations/${registration_id}/cancel`
                    : `${base}/${action}`,
        );
    }
    return (
        <ActivityShell title={titles[action]}>
            <Link className={catalogLink} href={base}>
                返回{a ? '活动' : '列表'}
            </Link>
            {a && (
                <p>
                    {a.title} · 已确认 {a.confirmed} / 容量 {a.capacity}
                </p>
            )}
            {customer && (
                <p>
                    {customer.name} ·{' '}
                    {customer.registered ? '已注册' : '未注册'} ·{' '}
                    {customer.status === 'Active' ? '有效' : '非有效会员'} ·{' '}
                    {customer.as_of_date} 会员：{customer.level}
                    。预览仅供核对，提交时重新验证资格。
                </p>
            )}
            <MutationPanel
                title={titles[action]}
                description={
                    action === 'archive'
                        ? '归档后停止新报名，保留确认名额与历史。'
                        : action === 'cancel'
                          ? '取消此客户报名并保留原确认历史；已确认名额会释放。'
                          : '请核对资料。系统会重新验证当前状态及权限。'
                }
                processing={form.processing}
                errors={form.errors}
                onSend={send}
            >
                {catalog && (
                    <>
                        <p>
                            日期时间均为奥克兰当地时间。结束时间可留空；容量 0
                            表示没有可确认名额。
                        </p>
                        <fieldset className="grid gap-4 sm:grid-cols-2">
                            <legend className="mb-4 font-semibold">
                                活动资料与安排
                            </legend>
                            {(
                                [
                                    'title',
                                    'description',
                                    'location',
                                    'starts_at',
                                    'ends_at',
                                    'capacity',
                                ] as const
                            ).map((k, i) => (
                                <label
                                    className={
                                        k === 'description'
                                            ? 'block space-y-2 text-sm font-medium sm:col-span-2'
                                            : 'block space-y-2 text-sm font-medium'
                                    }
                                    key={k}
                                >
                                    {
                                        [
                                            '活动名称',
                                            '活动说明（可选）',
                                            '地点（可选）',
                                            '开始时间（奥克兰）',
                                            '结束时间（可选）',
                                            '容量',
                                        ][i]
                                    }
                                    <input
                                        className={adminInput}
                                        type={
                                            k.endsWith('_at')
                                                ? 'datetime-local'
                                                : k === 'capacity'
                                                  ? 'number'
                                                  : 'text'
                                        }
                                        required={[
                                            'title',
                                            'starts_at',
                                            'capacity',
                                        ].includes(k)}
                                        min={k === 'capacity' ? 0 : undefined}
                                        max={
                                            k === 'capacity'
                                                ? 2147483647
                                                : undefined
                                        }
                                        maxLength={
                                            k === 'title'
                                                ? 500
                                                : k === 'description'
                                                  ? 20000
                                                  : 1000
                                        }
                                        value={form.data[k]}
                                        onChange={(e) =>
                                            form.setData(k, e.target.value)
                                        }
                                    />
                                </label>
                            ))}
                        </fieldset>
                    </>
                )}
                {reason && (
                    <label className="block space-y-2 text-sm font-medium">
                        操作原因
                        <textarea
                            className={adminInput}
                            required
                            maxLength={2000}
                            value={form.data.reason}
                            onChange={(e) =>
                                form.setData('reason', e.target.value)
                            }
                        />
                    </label>
                )}
                {action === 'confirm' && (
                    <p>
                        仅已注册且有效的 VIP
                        客户可以新增确认。待确认不占名额；已取消报名不能重新确认。
                    </p>
                )}
            </MutationPanel>
        </ActivityShell>
    );
}
