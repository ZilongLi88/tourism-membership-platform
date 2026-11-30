import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { FieldError } from '@/components/application/form-feedback';
import { SubmitButton } from '@/components/application/submission';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { CustomerAuthLink } from '@/components/application/customer-auth-link';
import PublicLayout from '@/layouts/public-layout';

export default function CustomerLoginPage({
    continuation,
    register_url = '/register',
}: {
    register_url?: string;
    continuation: string | null;
}) {
    // Remount when server-issued continuation changes; never retain password across stages.
    return (
        <PublicLayout title="会员登录">
            <Link href="/recovery" className="underline">
                忘记密码？
            </Link>
            <LoginForm
                key={continuation ?? 'initial'}
                continuation={continuation}
            />
            <CustomerAuthLink href={register_url}>
                <span>还不是会员？立即注册</span>
                <span className="text-sm">Not a member yet? Register now</span>
            </CustomerAuthLink>
        </PublicLayout>
    );
}

function LoginForm({ continuation }: { continuation: string | null }) {
    const form = useForm({
        name: '',
        date_of_birth: '',
        phone: '',
        password: '',
    });
    const fields = continuation
        ? [
              {
                  name: 'phone' as const,
                  label: '完整电话号码（如需要）',
                  type: 'tel',
                  autocomplete: 'tel',
              },
          ]
        : [
              {
                  name: 'name' as const,
                  label: '姓名',
                  type: 'text',
                  autocomplete: 'name',
              },
              {
                  name: 'date_of_birth' as const,
                  label: '出生日期',
                  type: 'date',
                  autocomplete: 'bday',
              },
          ];
    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) =>
            continuation
                ? { continuation, phone: data.phone, password: data.password }
                : {
                      name: data.name,
                      date_of_birth: data.date_of_birth,
                      password: data.password,
                  },
        );
        form.post(continuation ? '/login/disambiguate' : '/login', {
            onFinish: () => form.reset('password'),
        });
    }
    return (
        <form
            onSubmit={submit}
            className="max-w-md space-y-6"
            aria-busy={form.processing}
        >
            {continuation && (
                <p role="status">
                    请检查登录信息。如需要，请补充完整电话号码并重新输入密码。
                </p>
            )}
            {fields.map((field) => (
                <div key={field.name} className="space-y-2">
                    <Label htmlFor={`customer-${field.name}`}>
                        {field.label}
                    </Label>
                    <Input
                        id={`customer-${field.name}`}
                        name={field.name}
                        type={field.type}
                        autoComplete={field.autocomplete}
                        required={field.name !== 'phone'}
                        value={form.data[field.name]}
                        onChange={(event) =>
                            form.setData(field.name, event.target.value)
                        }
                        aria-invalid={Boolean(form.errors[field.name])}
                        aria-describedby={
                            form.errors[field.name]
                                ? `customer-${field.name}-error`
                                : undefined
                        }
                    />
                    <FieldError
                        id={`customer-${field.name}-error`}
                        message={form.errors[field.name]}
                    />
                </div>
            ))}
            <div className="space-y-2">
                <Label htmlFor="customer-password">密码</Label>
                <Input
                    id="customer-password"
                    name="password"
                    type="password"
                    autoComplete="current-password"
                    required
                    value={form.data.password}
                    onChange={(event) =>
                        form.setData('password', event.target.value)
                    }
                    aria-invalid={Boolean(form.errors.password)}
                    aria-describedby={
                        form.errors.password
                            ? 'customer-password-error'
                            : undefined
                    }
                />
                <FieldError
                    id="customer-password-error"
                    message={form.errors.password}
                />
            </div>
            <SubmitButton processing={form.processing} busyLabel="正在登录…">
                登录
            </SubmitButton>
            {continuation && (
                <button
                    type="button"
                    className="block underline focus-visible:outline-2"
                    onClick={() => {
                        // Local restart creates no authority: only the next server submission can replace the query.
                        window.location.assign('/login?restart=1');
                    }}
                >
                    重新输入姓名和出生日期
                </button>
            )}
        </form>
    );
}
