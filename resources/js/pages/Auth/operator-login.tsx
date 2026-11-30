import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { FieldError } from '@/components/application/form-feedback';
import { SubmitButton } from '@/components/application/submission';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import PublicLayout from '@/layouts/public-layout';

export default function OperatorLoginPage() {
    // No remember key, browser storage, client-generated operation key or account claims.
    const form = useForm({ email: '', password: '' });
    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.post('/admin/login', { onFinish: () => form.reset('password') });
    }
    return (
        <PublicLayout title="运营管理登录">
            <form
                onSubmit={submit}
                className="max-w-md space-y-6"
                aria-busy={form.processing}
            >
                <div className="space-y-2">
                    <Label htmlFor="operator-email">操作员邮箱</Label>
                    <Input
                        id="operator-email"
                        name="email"
                        type="email"
                        autoComplete="username"
                        required
                        value={form.data.email}
                        onChange={(event) =>
                            form.setData('email', event.target.value)
                        }
                        aria-invalid={Boolean(form.errors.email)}
                        aria-describedby={
                            form.errors.email
                                ? 'operator-email-error'
                                : undefined
                        }
                    />
                    <FieldError
                        id="operator-email-error"
                        message={form.errors.email}
                    />
                </div>
                <div className="space-y-2">
                    <Label htmlFor="operator-password">密码</Label>
                    <Input
                        id="operator-password"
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
                                ? 'operator-password-error'
                                : undefined
                        }
                    />
                    <FieldError
                        id="operator-password-error"
                        message={form.errors.password}
                    />
                </div>
                <SubmitButton
                    processing={form.processing}
                    busyLabel="正在登录…"
                >
                    登录
                </SubmitButton>
            </form>
        </PublicLayout>
    );
}
