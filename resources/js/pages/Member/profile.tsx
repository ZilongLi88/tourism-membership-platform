import { useMemberLanguage } from '@/components/member/language';
import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { FieldError } from '@/components/application/form-feedback';
import { SubmitButton } from '@/components/application/submission';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { MemberShell } from '@/components/member/portal';

type Profile = {
    name: string;
    date_of_birth: string | null;
    phone: string | null;
    phone_verified: boolean;
    email: string | null;
    home_address: string | null;
};
type Props = {
    profile: Profile;
    operation_key: string;
    verification: { stage: string; continuation: string | null };
};
export default function ProfilePage(props: Props) {
    return (
        <MemberShell title="个人资料">
            <ProfileForm key={props.operation_key} {...props} />
        </MemberShell>
    );
}
function ProfileForm({ profile, operation_key, verification }: Props) {
    const { t } = useMemberLanguage();
    const form = useForm({
        name: profile.name,
        date_of_birth: profile.date_of_birth ?? '',
        phone: profile.phone ?? '',
        email: profile.email ?? '',
        home_address: profile.home_address ?? '',
        current_password: '',
    });
    const send = useForm({});
    const verify = useForm({
        continuation: verification.continuation,
        code: '',
    });
    const fields = [
        'name',
        'date_of_birth',
        'phone',
        'email',
        'home_address',
    ] as const;
    const labels = {
        name: t('姓名', 'Name'),
        date_of_birth: t('出生日期', 'Date of birth'),
        phone: t('手机号码', 'Mobile'),
        email: t('电子邮箱（选填）', 'Email (optional)'),
        home_address: t('住址（选填）', 'Address (optional)'),
    };
    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) => ({
            ...Object.fromEntries(
                fields
                    .filter((field) => data[field] !== (profile[field] ?? ''))
                    .map((field) => [field, data[field]]),
            ),
            current_password: data.current_password,
            operation_key,
        }));
        form.post('/member/profile', {
            onFinish: () => form.reset('current_password'),
        });
    }
    return (
        <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(16rem,0.65fr)]">
            <p className="rounded-xl border border-border bg-card p-5 text-sm leading-7 lg:col-span-2">
                {t(
                    '修改姓名、出生日期或手机号码时，请输入当前密码。手机号码更换后需要重新验证。',
                    'Your current password is required to change identity details. A new mobile number must be verified again.',
                )}
            </p>
            <form
                className="space-y-5 rounded-2xl border border-border bg-card p-5 sm:p-7"
                onSubmit={submit}
                aria-busy={form.processing}
            >
                <h2 className="text-lg font-semibold">
                    {t('基本资料', 'Personal details')}
                </h2>
                {fields.map((field) => (
                    <div key={field} className="space-y-2">
                        <Label htmlFor={field}>{labels[field]}</Label>
                        <Input
                            id={field}
                            className="min-h-12 text-base"
                            name={field}
                            value={form.data[field]}
                            onChange={(event) =>
                                form.setData(field, event.target.value)
                            }
                            type={
                                field === 'date_of_birth'
                                    ? 'date'
                                    : field === 'phone'
                                      ? 'tel'
                                      : field === 'email'
                                        ? 'email'
                                        : 'text'
                            }
                            autoComplete={
                                field === 'date_of_birth'
                                    ? 'bday'
                                    : field === 'phone'
                                      ? 'tel'
                                      : field === 'home_address'
                                        ? 'street-address'
                                        : field
                            }
                            aria-describedby={field + '-error'}
                        />
                        <FieldError
                            id={field + '-error'}
                            message={form.errors[field]}
                        />
                    </div>
                ))}
                <Label htmlFor="current_password">
                    {t('当前密码（修改身份信息时必填）', 'Current password')}
                </Label>
                <Input
                    id="current_password"
                    className="min-h-12"
                    type="password"
                    autoComplete="current-password"
                    value={form.data.current_password}
                    onChange={(event) =>
                        form.setData('current_password', event.target.value)
                    }
                />
                <FieldError
                    id="current-password-error"
                    message={form.errors.current_password}
                />
                <SubmitButton processing={form.processing}>
                    {t('保存资料', 'Save details')}
                </SubmitButton>
            </form>
            <section
                aria-label="手机验证"
                className="space-y-4 rounded-2xl border border-border bg-card p-5 sm:p-7"
            >
                <h2 className="text-lg font-semibold">
                    {t('手机验证', 'Phone verification')}
                </h2>
                <p
                    role="status"
                    className="text-sm leading-6 text-muted-foreground"
                >
                    {profile.phone_verified
                        ? t('手机已验证', 'Phone verified')
                        : t(
                              '手机尚未验证，暂时不能用于找回密码。',
                              'Verify your phone before using it for password recovery.',
                          )}
                </p>
                {!profile.phone_verified && (
                    <>
                        <form
                            onSubmit={(event) => {
                                event.preventDefault();
                                send.post('/member/profile/phone');
                            }}
                        >
                            <SubmitButton processing={send.processing}>
                                {t(
                                    '请求手机验证码',
                                    'Request verification code',
                                )}
                            </SubmitButton>
                        </form>
                        <p>
                            {t(
                                '仅支持新西兰手机。重发请等待60秒。',
                                'NZ mobile numbers only. Wait 60 seconds before resending.',
                            )}
                        </p>
                        {verification.continuation && (
                            <form
                                className="space-y-3"
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    verify.post(
                                        '/member/profile/phone/verify',
                                        {
                                            onFinish: () =>
                                                verify.reset('code'),
                                        },
                                    );
                                }}
                            >
                                <Label htmlFor="code">
                                    {t('验证码', 'Verification code')}
                                </Label>
                                <Input
                                    id="code"
                                    className="min-h-12"
                                    inputMode="numeric"
                                    autoComplete="one-time-code"
                                    value={verify.data.code}
                                    onChange={(event) =>
                                        verify.setData(
                                            'code',
                                            event.target.value,
                                        )
                                    }
                                />
                                <FieldError
                                    id="code-error"
                                    message={verify.errors.code}
                                />
                                <SubmitButton processing={verify.processing}>
                                    {t('验证手机', 'Verify phone')}
                                </SubmitButton>
                            </form>
                        )}
                    </>
                )}
            </section>
        </div>
    );
}
