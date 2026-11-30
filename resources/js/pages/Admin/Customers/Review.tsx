import { useForm } from '@inertiajs/react';
import { CustomerShell } from '@/components/admin/customers';
import { MutationPanel, adminInput } from '@/components/admin/mutation-panel';
import type { AdminCustomer } from '@/types/admin-customers';
interface Props {
    customer: AdminCustomer;
    kind: 'enrollment' | 'recovery';
    eligible: boolean;
    profile: {
        name: string;
        phone: string | null;
        date_of_birth: string | null;
        email: string | null;
        home_address: string | null;
    };
    operation_key: string | null;
    issued: {
        handoff?: string;
        expires_at?: string;
        completed?: boolean;
    } | null;
}
export default function Review(props: Props) {
    return (
        <CustomerShell
            title={
                props.kind === 'enrollment' ? '注册身份审核' : '账户恢复审核'
            }
            customer={props.customer}
            readOnly={false}
        >
            <section className="space-y-3 rounded border-2 border-amber-600 p-5">
                <h2 className="text-xl font-semibold">仅限本地 / 测试</h2>
                <p>
                    正式启用前须批准身份凭据处理及安全交接程序。搜索结果、姓名生日或共用电话不构成身份确认。
                </p>
                <p>
                    请核对所选客户的原始历史资料，并完成独立同一人核实。此操作不会合并客户、修改资料或解锁账户。
                </p>
            </section>
            {props.issued?.handoff && (
                <section className="space-y-3 rounded border p-5">
                    <h2 className="text-xl font-semibold">交接已签发</h2>
                    <p>
                        仅在已核实的陪同交接中提供给客户。30
                        分钟内在注册页面使用，完成后不可再次注册。不要放入网址或日志。
                    </p>
                    <label htmlFor="enrollment-handoff">注册交接凭据</label>
                    <textarea
                        id="enrollment-handoff"
                        className={adminInput}
                        rows={5}
                        readOnly
                        autoComplete="off"
                        value={props.issued.handoff}
                    />
                </section>
            )}
            {props.issued?.completed && (
                <p role="status">
                    恢复授权已发送至已核实的客户浏览器。请客户刷新恢复页面，自行设置密码。
                </p>
            )}
            {props.eligible ? (
                <ReviewForm key={props.operation_key} {...props} />
            ) : (
                <p role="status">
                    当前状态不允许此操作。请保留人工审核；不能创建替代身份或绕过账户限制。
                </p>
            )}
        </CustomerShell>
    );
}
function ReviewForm({ customer, kind, profile, operation_key }: Props) {
    const form = useForm({
        operation_key: operation_key ?? '',
        method: '',
        evidence_reference: '',
        reason: '',
        confirmed: false,
        name: profile.name,
        phone: profile.phone ?? '',
        date_of_birth: profile.date_of_birth ?? '',
        email: profile.email ?? '',
        home_address: profile.home_address ?? '',
        pairing_reference: '',
    });
    return (
        <MutationPanel
            title={kind === 'enrollment' ? '批准注册交接' : '批准一次恢复授权'}
            description={`确认已独立核实 ${customer.name} 是所选历史客户。仅向该客户的已核实交接提供授权；原因：${form.data.reason}`}
            processing={form.processing}
            errors={form.errors}
            onSend={() => {
                form.transform((data) => {
                    const {
                        name,
                        phone,
                        date_of_birth,
                        email,
                        home_address,
                        pairing_reference,
                        ...review
                    } = data;
                    return kind === 'enrollment'
                        ? {
                              ...review,
                              name,
                              phone,
                              date_of_birth,
                              email,
                              home_address,
                          }
                        : { ...review, pairing_reference };
                });
                form.post(`/admin/customers/${customer.id}/${kind}`);
            }}
        >
            {kind === 'enrollment' ? (
                <fieldset className="grid gap-4 sm:grid-cols-2">
                    <legend className="mb-3 font-semibold">
                        本次注册的准确资料（不会在审核时修改客户）
                    </legend>
                    {(
                        [
                            'name',
                            'phone',
                            'date_of_birth',
                            'email',
                            'home_address',
                        ] as const
                    ).map((k) => (
                        <label key={k}>
                            {
                                {
                                    name: '姓名',
                                    phone: '新西兰手机',
                                    date_of_birth: '出生日期',
                                    email: '邮箱（选填）',
                                    home_address: '地址（选填）',
                                }[k]
                            }
                            <input
                                required={
                                    !['email', 'home_address'].includes(k)
                                }
                                className={adminInput}
                                type={
                                    k === 'date_of_birth'
                                        ? 'date'
                                        : k === 'email'
                                          ? 'email'
                                          : 'text'
                                }
                                value={form.data[k]}
                                onChange={(e) =>
                                    form.setData(k, e.target.value)
                                }
                            />
                        </label>
                    ))}
                </fieldset>
            ) : (
                <label className="block">
                    客户浏览器配对码
                    <input
                        required
                        className={adminInput}
                        autoComplete="off"
                        value={form.data.pairing_reference}
                        onChange={(e) =>
                            form.setData('pairing_reference', e.target.value)
                        }
                    />
                    <span>
                        客户须在自己的未登录浏览器打开 /recovery/assisted
                        并开始配对。核实本人后输入该码；不会向管理员显示新密码或重置令牌。
                    </span>
                </label>
            )}
            {(['method', 'evidence_reference', 'reason'] as const).map((k) => (
                <label className="block" key={k}>
                    {
                        {
                            method: '已完成的核实方法',
                            evidence_reference: '受控证据参考',
                            reason: '审核原因',
                        }[k]
                    }
                    <textarea
                        required
                        className={adminInput}
                        value={form.data[k]}
                        onChange={(e) => form.setData(k, e.target.value)}
                    />
                </label>
            ))}
            <label className="flex min-h-12 items-center gap-3">
                <input
                    type="checkbox"
                    required
                    checked={form.data.confirmed}
                    onChange={(e) =>
                        form.setData('confirmed', e.target.checked)
                    }
                />
                我已核实此人确为所选客户，且完成安全交接准备。
            </label>
        </MutationPanel>
    );
}
