import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { FieldError } from '@/components/application/form-feedback';
import { SubmitButton } from '@/components/application/submission';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import PublicLayout from '@/layouts/public-layout';

type Props = {
    stage: 'identity' | 'disambiguate' | 'otp' | 'reset' | 'help';
    continuation: string | null;
    assisted_available?: boolean;
};
export default function Recovery(props: Props) {
    return (
        <PublicLayout title="找回密码">
            <RecoveryForm key={props.stage + props.continuation} {...props} />
        </PublicLayout>
    );
}
function RecoveryForm({
    stage,
    continuation,
    assisted_available = false,
}: Props) {
    const form = useForm({
        name: '',
        date_of_birth: '',
        phone: '',
        code: '',
        password: '',
        password_confirmation: '',
    });
    const send = useForm({ continuation });
    const help = useForm({});
    const restart = useForm({});
    const fields =
        stage === 'identity'
            ? (['name', 'date_of_birth'] as const)
            : stage === 'disambiguate'
              ? (['phone'] as const)
              : stage === 'otp'
                ? (['code'] as const)
                : (['password', 'password_confirmation'] as const);
    const labels = {
        name: '姓名',
        date_of_birth: '出生日期',
        phone: '手机号码',
        code: '验证码',
        password: '新密码',
        password_confirmation: '确认新密码',
    };
    const action =
        stage === 'identity'
            ? 'identity'
            : stage === 'disambiguate'
              ? 'disambiguate'
              : stage === 'otp'
                ? 'verify'
                : 'reset';
    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) =>
            Object.fromEntries([
                ...fields.map((field) => [field, data[field]]),
                ...(stage === 'identity'
                    ? []
                    : [['continuation', continuation]]),
            ]),
        );
        form.post('/recovery/' + action, {
            onFinish: () =>
                form.reset('code', 'password', 'password_confirmation'),
        });
    }
    return (
        <div className="mx-auto max-w-lg space-y-6">
            <p role="status">
                {stage === 'identity'
                    ? '第一步：填写登录身份信息。'
                    : stage === 'disambiguate'
                      ? '需要补充信息，请填写手机号码。'
                      : stage === 'otp'
                        ? '第二步：请求并输入验证码。'
                        : stage === 'reset'
                          ? '第三步：设置新密码。完成后请重新登录。'
                          : '无法完成自助找回。请检查信息，或联系工作人员寻求帮助。'}
            </p>
            {stage === 'help' && assisted_available && (
                <Link
                    className="inline-flex min-h-12 items-center rounded border px-4 underline"
                    href="/recovery/assisted"
                >
                    在工作人员协助下开始安全配对（本地 / 测试）
                </Link>
            )}
            {stage !== 'help' && (
                <>
                    {stage === 'otp' && (
                        <form
                            onSubmit={(event) => {
                                event.preventDefault();
                                send.post('/recovery/send');
                            }}
                        >
                            <SubmitButton processing={send.processing}>
                                请求／重发验证码
                            </SubmitButton>
                            <p className="mt-2 text-sm">
                                重发请至少等待60秒。验证码5分钟内有效。
                            </p>
                        </form>
                    )}
                    <form
                        onSubmit={submit}
                        className="space-y-5"
                        aria-busy={form.processing}
                    >
                        {fields.map((field) => (
                            <div key={field} className="space-y-2">
                                <Label htmlFor={field}>{labels[field]}</Label>
                                <Input
                                    className="min-h-12 text-lg"
                                    id={field}
                                    name={field}
                                    value={form.data[field]}
                                    onChange={(event) =>
                                        form.setData(field, event.target.value)
                                    }
                                    required
                                    type={
                                        field.includes('password')
                                            ? 'password'
                                            : field === 'date_of_birth'
                                              ? 'date'
                                              : field === 'phone'
                                                ? 'tel'
                                                : 'text'
                                    }
                                    autoComplete={
                                        field.includes('password')
                                            ? 'new-password'
                                            : field === 'code'
                                              ? 'one-time-code'
                                              : field === 'name'
                                                ? 'name'
                                                : field === 'phone'
                                                  ? 'tel'
                                                  : 'bday'
                                    }
                                    inputMode={
                                        field === 'code' ? 'numeric' : undefined
                                    }
                                    aria-describedby={field + '-error'}
                                />
                                <FieldError
                                    id={field + '-error'}
                                    message={form.errors[field]}
                                />
                            </div>
                        ))}
                        <SubmitButton processing={form.processing}>
                            {stage === 'reset' ? '保存新密码' : '继续'}
                        </SubmitButton>
                    </form>
                    <form
                        onSubmit={(event) => {
                            event.preventDefault();
                            help.post('/recovery/help');
                        }}
                    >
                        <SubmitButton processing={help.processing}>
                            无法使用手机／需要帮助
                        </SubmitButton>
                    </form>
                </>
            )}
            <form
                onSubmit={(event) => {
                    event.preventDefault();
                    restart.post('/recovery/restart');
                }}
            >
                <SubmitButton processing={restart.processing}>
                    重新开始
                </SubmitButton>
            </form>
            <Link className="underline" href="/login">
                返回会员登录
            </Link>
        </div>
    );
}
