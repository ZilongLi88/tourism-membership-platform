import { router, useForm } from '@inertiajs/react';
import PublicLayout from '@/layouts/public-layout';
import { FormErrors } from '@/components/application/form-feedback';
import { SubmitButton } from '@/components/application/submission';
import { Button } from '@/components/ui/button';
import { adminInput } from '@/components/admin/mutation-panel';
export default function AssistedRecovery({
    stage,
    pair,
    continuation,
}: {
    stage: 'start' | 'waiting' | 'reset' | 'expired';
    pair: string | null;
    continuation: string | null;
}) {
    const start = useForm({});
    const reset = useForm({
        continuation: continuation ?? '',
        password: '',
        password_confirmation: '',
    });
    return (
        <PublicLayout title="人工协助恢复账户">
            <div className="mx-auto max-w-xl space-y-6">
                <p>
                    仅限本地 /
                    测试。请在已核实身份的工作人员协助下继续。不要把配对码交给未经核实的人。
                </p>
                {stage === 'expired' && (
                    <p role="status">
                        配对或授权已过期。请重新与工作人员核实后开始。
                    </p>
                )}
                {(stage === 'start' || stage === 'expired') && (
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            start.post('/recovery/assisted');
                        }}
                    >
                        <FormErrors errors={start.errors} />
                        <SubmitButton processing={start.processing}>
                            开始安全配对
                        </SubmitButton>
                    </form>
                )}
                {stage === 'waiting' && (
                    <section className="space-y-4">
                        <p>
                            请将下方配对码提供给正在协助您核实身份的工作人员。
                        </p>
                        <label>
                            浏览器配对码
                            <textarea
                                className={adminInput}
                                rows={3}
                                readOnly
                                autoComplete="off"
                                value={pair ?? ''}
                            />
                        </label>
                        <Button
                            className="min-h-12"
                            onClick={() => router.reload()}
                        >
                            检查审核结果
                        </Button>
                    </section>
                )}
                {stage === 'reset' && (
                    <form
                        className="space-y-5"
                        onSubmit={(e) => {
                            e.preventDefault();
                            reset.transform((data) => ({
                                ...data,
                                continuation: continuation ?? '',
                            }));
                            reset.post('/recovery/assisted/reset', {
                                onFinish: () =>
                                    reset.reset(
                                        'password',
                                        'password_confirmation',
                                    ),
                            });
                        }}
                    >
                        <p>
                            身份审核已完成。请在五分钟内设置新密码，完成后返回登录。工作人员无需知道您的密码。
                        </p>
                        <label className="block">
                            新密码
                            <input
                                required
                                type="password"
                                autoComplete="new-password"
                                className={adminInput}
                                value={reset.data.password}
                                onChange={(e) =>
                                    reset.setData('password', e.target.value)
                                }
                            />
                        </label>
                        <label className="block">
                            确认新密码
                            <input
                                required
                                type="password"
                                autoComplete="new-password"
                                className={adminInput}
                                value={reset.data.password_confirmation}
                                onChange={(e) =>
                                    reset.setData(
                                        'password_confirmation',
                                        e.target.value,
                                    )
                                }
                            />
                        </label>
                        <FormErrors errors={reset.errors} />
                        <SubmitButton processing={reset.processing}>
                            保存新密码并返回登录
                        </SubmitButton>
                    </form>
                )}
            </div>
        </PublicLayout>
    );
}
