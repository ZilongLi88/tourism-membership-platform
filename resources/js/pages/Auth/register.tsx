import { useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { FieldError } from '@/components/application/form-feedback';
import { SubmitButton } from '@/components/application/submission';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { CustomerAuthLink } from '@/components/application/customer-auth-link';
import PublicLayout from '@/layouts/public-layout';

type Props = {
    login_url?: string;
    locale: 'zh' | 'en';
    today: string;
    password_requirements?: { minimum: number; zh: string[]; en: string[] };
    restart_reason?: 'intent_unavailable' | 'proof_expired' | null;
    stage: 'details' | 'otp' | 'complete';
    continuation: string | null;
    operation_key: string | null;
};
export default function RegistrationPage(props: Props) {
    return (
        <PublicLayout title="会员注册">
            <RegistrationForm
                key={props.stage + props.continuation}
                {...props}
            />
            <CustomerAuthLink href={props.login_url ?? '/login'}>
                <span>已经是会员？返回登录</span>
                <span className="text-sm">Already a member? Log in</span>
            </CustomerAuthLink>
        </PublicLayout>
    );
}
function RegistrationForm({
    stage,
    continuation,
    operation_key,
    locale: initialLocale,
    today,
    password_requirements,
    restart_reason,
}: Props) {
    const [locale, setLocale] = useState(initialLocale);
    const [passwordRetry, setPasswordRetry] = useState(false);
    const [clientErrors, setClientErrors] = useState<Record<string, string>>(
        {},
    );
    const english = locale === 'en';
    const headers = { 'X-Registration-Locale': locale };
    const englishLabels: Record<string, string> = {
        name: 'Name',
        phone: 'New Zealand mobile number',
        date_of_birth: 'Date of birth',
        email: 'Email (optional)',
        home_address: 'Home address (optional)',
        handoff: 'Registration handoff supplied by staff (optional)',
        code: '8-digit verification code',
        password: 'Password',
        password_confirmation: 'Confirm password',
    };
    const limits: Record<string, number> = {
        name: 512,
        phone: 64,
        email: 255,
        home_address: 1000,
        handoff: 4096,
        code: 8,
    };
    const form = useForm({
        name: '',
        phone: '',
        date_of_birth: '',
        email: '',
        home_address: '',
        handoff: '',
        code: '',
        password: '',
        password_confirmation: '',
    });
    const send = useForm({ continuation });
    const restart = useForm({ continuation });
    const fields =
        stage === 'details'
            ? [
                  {
                      name: 'name' as const,
                      label: '姓名',
                      type: 'text',
                      auto: 'name',
                      optional: false,
                  },
                  {
                      name: 'phone' as const,
                      label: '新西兰手机号码',
                      type: 'tel',
                      auto: 'tel',
                      optional: false,
                  },
                  {
                      name: 'date_of_birth' as const,
                      label: '出生日期',
                      type: 'date',
                      auto: 'bday',
                      optional: false,
                  },
                  {
                      name: 'email' as const,
                      label: '电子邮箱（选填）',
                      type: 'email',
                      auto: 'email',
                      optional: true,
                  },
                  {
                      name: 'handoff' as const,
                      label: '工作人员提供的注册交接凭据（选填）',
                      type: 'text',
                      auto: 'off',
                      optional: true,
                  },
                  {
                      name: 'home_address' as const,
                      label: '家庭住址（选填）',
                      type: 'text',
                      auto: 'street-address',
                      optional: true,
                  },
              ]
            : stage === 'otp'
              ? [
                    {
                        name: 'code' as const,
                        label: '8位验证码',
                        type: 'text',
                        auto: 'one-time-code',
                        optional: false,
                    },
                ]
              : [
                    {
                        name: 'password' as const,
                        label: '设置密码',
                        type: 'password',
                        auto: 'new-password',
                        optional: false,
                    },
                    {
                        name: 'password_confirmation' as const,
                        label: '确认密码',
                        type: 'password',
                        auto: 'new-password',
                        optional: false,
                    },
                ];
    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) =>
            stage === 'details'
                ? {
                      name: data.name,
                      phone: data.phone,
                      date_of_birth: data.date_of_birth,
                      email: data.email,
                      home_address: data.home_address,
                      handoff: data.handoff,
                  }
                : stage === 'otp'
                  ? { continuation, code: data.code }
                  : {
                        continuation,
                        operation_key,
                        password: data.password,
                        password_confirmation: data.password_confirmation,
                    },
        );
        form.post(
            stage === 'details'
                ? '/register'
                : stage === 'otp'
                  ? '/register/otp/verify'
                  : '/register/complete',
            {
                headers,
                onError: () => {
                    if (stage === 'complete') setPasswordRetry(true);
                },
                onFinish: () =>
                    form.reset('password', 'password_confirmation', 'code'),
            },
        );
    }
    return (
        <div className="max-w-lg space-y-6" lang={locale}>
            <label className="grid gap-2 text-sm">
                语言 / Language
                <select
                    className="min-h-11 rounded border bg-background px-3"
                    value={locale}
                    onChange={(event) => {
                        setLocale(event.target.value as 'zh' | 'en');
                        form.clearErrors();
                        setClientErrors({});
                        event.currentTarget
                            .closest('div[lang]')
                            ?.querySelectorAll('input')
                            .forEach((input) => input.setCustomValidity(''));
                    }}
                >
                    <option value="zh">中文</option>
                    <option value="en">English</option>
                </select>
            </label>
            <p role="status">
                {english ? (
                    `Step ${stage === 'details' ? 1 : stage === 'otp' ? 2 : 3} of 3: ${stage === 'details' ? 'Your details' : stage === 'otp' ? 'Verify your mobile' : 'Set a password'}`
                ) : (
                    <>
                        第{' '}
                        {stage === 'details'
                            ? '1'
                            : stage === 'otp'
                              ? '2'
                              : '3'}{' '}
                        步，共3步：
                        {stage === 'details'
                            ? '填写资料'
                            : stage === 'otp'
                              ? '验证手机'
                              : '设置密码并完成注册'}
                    </>
                )}
            </p>
            {restart_reason && (
                <div
                    role="alert"
                    className="space-y-2 rounded-lg border border-amber-300 bg-amber-50 p-4 text-amber-950"
                >
                    <p>
                        {restart_reason === 'intent_unavailable'
                            ? english
                                ? 'This registration has expired or is no longer valid. Start again by entering your details below and verifying a new code.'
                                : '本次注册已过期或不再有效。请在下方重新填写资料，并获取新验证码完成验证。'
                            : english
                              ? 'Your verification code or proof has expired. Request a new code and verify it, or use Restart registration below to begin again. The previous code cannot be reused.'
                              : '验证码或验证凭据已过期。请获取新验证码并验证，或使用下方“重新开始注册”重新填写资料。旧验证码不可再次使用。'}
                    </p>
                </div>
            )}
            {stage === 'complete' && (
                <section
                    aria-label={english ? 'Password requirements' : '密码要求'}
                    className="space-y-2 rounded-lg border bg-muted/40 p-4"
                >
                    <h2 className="font-semibold">
                        {english ? 'Password requirements' : '密码要求'}
                    </h2>
                    <ul className="list-inside list-disc space-y-1 text-sm">
                        {password_requirements?.[english ? 'en' : 'zh'].map(
                            (requirement) => (
                                <li key={requirement}>{requirement}</li>
                            ),
                        )}
                    </ul>
                    <p className="text-sm">
                        {english
                            ? 'For security, both password fields are cleared after every submission. If submission fails, re-enter both passwords to try again.'
                            : '为保护密码，每次提交后两个密码栏都会清空。如提交失败，请重新输入密码和确认密码后重试。'}
                    </p>
                </section>
            )}
            {stage === 'complete' && passwordRetry && (
                <p role="alert" className="rounded-lg border p-4">
                    {english
                        ? 'Registration was not completed. Both password fields have been cleared for security. Correct the errors and enter both passwords again.'
                        : '注册尚未完成。为保护密码，两个密码栏已清空。请根据提示修正并重新输入两次密码。'}
                </p>
            )}
            {stage === 'otp' && (
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        send.post('/register/otp', { headers });
                    }}
                >
                    <p className="mb-4">
                        请获取验证码。重新发送需等待至少60秒。
                    </p>
                    <SubmitButton
                        processing={send.processing}
                        busyLabel="正在请求…"
                    >
                        获取或重新发送验证码
                    </SubmitButton>
                </form>
            )}
            <form
                onSubmit={submit}
                className="space-y-6"
                aria-busy={form.processing}
            >
                {fields.map((field) => (
                    <div key={field.name} className="space-y-2">
                        <Label htmlFor={`registration-${field.name}`}>
                            {english ? englishLabels[field.name] : field.label}
                        </Label>
                        <Input
                            id={`registration-${field.name}`}
                            name={field.name}
                            type={field.type}
                            autoComplete={field.auto}
                            className="min-h-12 text-base"
                            required={!field.optional}
                            value={form.data[field.name]}
                            inputMode={
                                field.name === 'code' ? 'numeric' : undefined
                            }
                            maxLength={limits[field.name]}
                            max={
                                field.name === 'date_of_birth'
                                    ? today
                                    : undefined
                            }
                            pattern={
                                field.name === 'phone'
                                    ? '[+0-9 \\(\\)\\-]+'
                                    : undefined
                            }
                            title={
                                field.name === 'phone'
                                    ? english
                                        ? 'Use a New Zealand mobile number; local or +64 format, digits, spaces, parentheses and hyphens.'
                                        : '请输入新西兰手机号码；可用本地或 +64 格式、数字、空格、括号和连字符。'
                                    : undefined
                            }
                            onInvalid={(event) => {
                                const input = event.currentTarget;
                                const message = input.validity.valueMissing
                                    ? english
                                        ? 'This field is required.'
                                        : '请填写此项。'
                                    : field.name === 'date_of_birth'
                                      ? english
                                          ? 'Enter a valid date of birth no later than today in Auckland.'
                                          : '请输入有效出生日期，不能晚于奥克兰今天的日期。'
                                      : field.name === 'phone'
                                        ? english
                                            ? 'Enter a valid New Zealand mobile number in local or +64 format.'
                                            : '请输入有效的新西兰手机号码，可使用本地或 +64 格式。'
                                        : field.name === 'email'
                                          ? english
                                              ? 'Enter a valid email address or leave it blank.'
                                              : '请输入有效电子邮箱，也可留空。'
                                          : english
                                            ? 'Please check this field.'
                                            : '请检查此项填写内容。';
                                input.setCustomValidity(message);
                                setClientErrors((errors) => ({
                                    ...errors,
                                    [field.name]: message,
                                }));
                            }}
                            onChange={(e) => {
                                e.target.setCustomValidity('');
                                setClientErrors((errors) => ({
                                    ...errors,
                                    [field.name]: '',
                                }));
                                form.clearErrors(field.name);
                                form.setData(field.name, e.target.value);
                            }}
                            aria-invalid={Boolean(
                                clientErrors[field.name] ||
                                form.errors[field.name],
                            )}
                            aria-describedby={
                                clientErrors[field.name] ||
                                form.errors[field.name]
                                    ? `${field.name}-error`
                                    : undefined
                            }
                        />
                        {field.name === 'phone' && (
                            <p className="text-sm text-muted-foreground">
                                {english
                                    ? 'A valid NZ mobile is required. The server checks the number before you can continue.'
                                    : '仅支持有效的新西兰手机号码，继续前由系统核实。'}
                            </p>
                        )}
                        {field.name === 'date_of_birth' && (
                            <p className="text-sm text-muted-foreground">
                                {english
                                    ? `No later than ${today} (Auckland).`
                                    : `不能晚于 ${today}（奥克兰）。`}
                            </p>
                        )}
                        <FieldError
                            id={`${field.name}-error`}
                            message={
                                clientErrors[field.name] ||
                                form.errors[field.name]
                            }
                        />
                    </div>
                ))}
                <FieldError
                    id="registration-form-error"
                    message={(form.errors as Record<string, string>)._form}
                />
                <SubmitButton
                    processing={form.processing}
                    busyLabel="正在处理…"
                >
                    {english
                        ? stage === 'complete'
                            ? 'Complete registration'
                            : 'Continue'
                        : stage === 'complete'
                          ? '完成注册'
                          : '继续'}
                </SubmitButton>
            </form>
            {stage !== 'details' && (
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        restart.post('/register/restart', { headers });
                    }}
                >
                    <SubmitButton processing={restart.processing}>
                        {english ? 'Restart registration' : '重新开始注册'}
                    </SubmitButton>
                </form>
            )}
        </div>
    );
}
