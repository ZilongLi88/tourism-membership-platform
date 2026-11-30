// Test-only component showcase. No production route exposes this page.
import { useState } from 'react';
import { usePage } from '@inertiajs/react';
import PublicLayout from '@/layouts/public-layout';
import MemberLayout from '@/layouts/member-layout';
import AdminLayout from '@/layouts/admin-layout';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/application/form-feedback';
import {
    SubmitButton,
    LoadingState,
} from '@/components/application/submission';
import { EmptyState, ErrorState } from '@/components/application/states';
import { ConfirmationDialog } from '@/components/application/confirmation-dialog';
import type { ApplicationPageProps } from '@/types/application';

interface PreviewProps extends ApplicationPageProps {
    layout: 'public' | 'member' | 'admin';
}

export default function FoundationPreview() {
    const { layout, errors } = usePage<PreviewProps>().props;
    const Layout = {
        public: PublicLayout,
        member: MemberLayout,
        admin: AdminLayout,
    }[layout];
    const [processing, setProcessing] = useState(false);
    const [open, setOpen] = useState(false);
    const [confirmed, setConfirmed] = useState(false);
    const fieldError =
        typeof errors.example === 'string' ? errors.example : undefined;
    return (
        <Layout title="应用基础预览">
            <div className="space-y-2">
                <Label htmlFor="example">示例输入</Label>
                <Input
                    id="example"
                    aria-invalid={Boolean(fieldError)}
                    aria-describedby={fieldError ? 'example-error' : undefined}
                />
                <FieldError id="example-error" message={fieldError} />
            </div>
            <SubmitButton
                type="button"
                processing={processing}
                onClick={() => setProcessing(true)}
            >
                提交示例
            </SubmitButton>
            {processing && <LoadingState />}
            <EmptyState title="暂无内容" description="内容将在准备好后显示。" />
            <ErrorState title="暂时无法显示" description="请稍后再试。" />
            <ConfirmationDialog
                open={open}
                onOpenChange={setOpen}
                title="确认此操作？"
                description="这是通用确认界面示例。"
                trigger={<Button type="button">打开确认</Button>}
                onConfirm={() => {
                    setConfirmed(true);
                    setOpen(false);
                }}
            />
            {confirmed && <p role="status">已确认示例</p>}
        </Layout>
    );
}
