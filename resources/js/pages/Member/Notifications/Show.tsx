import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { FormErrors } from '@/components/application/form-feedback';
import { SubmitButton } from '@/components/application/submission';
import { MemberShell, MemberLink, Panel } from '@/components/member/portal';
import type { InboxItem } from '@/types/community';
export default function Notification({
    notification,
    operation_key,
}: {
    notification: InboxItem;
    operation_key: string | null;
}) {
    return (
        <MemberShell title="通知详情">
            <MemberLink href="/member/notifications">返回站内通知</MemberLink>
            <Panel title={notification.title}>
                <p role="status" className="text-lg font-semibold">
                    {notification.read_at ? '已读' : '未读'}
                </p>
                <p className="text-lg leading-relaxed">
                    {notification.message}
                </p>
                <time dateTime={notification.created_at.iso}>
                    {notification.created_at.label}
                </time>
                {operation_key && !notification.read_at && (
                    <MarkRead
                        key={operation_key}
                        id={notification.id}
                        operationKey={operation_key}
                    />
                )}
            </Panel>
        </MemberShell>
    );
}
function MarkRead({ id, operationKey }: { id: string; operationKey: string }) {
    const form = useForm({ operation_key: operationKey });
    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.patch(`/member/notifications/${id}/read`, {
            preserveScroll: true,
        });
    }
    return (
        <form
            onSubmit={submit}
            aria-busy={form.processing}
            className="space-y-4"
        >
            <FormErrors errors={form.errors} />
            <SubmitButton
                className="min-h-12 px-5 text-lg"
                processing={form.processing}
                busyLabel="正在标记…"
            >
                标为已读
            </SubmitButton>
        </form>
    );
}
