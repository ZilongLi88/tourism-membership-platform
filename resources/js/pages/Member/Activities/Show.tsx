import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { MemberShell, MemberLink, Panel } from '@/components/member/portal';
import { ActivityCard } from '@/components/member/activity';
import { ConfirmationDialog } from '@/components/application/confirmation-dialog';
import { FormErrors } from '@/components/application/form-feedback';
import { Button } from '@/components/ui/button';
import type { ActivitySummary } from '@/types/community';
import type { MembershipSummary } from '@/types/member';
export default function Activity({
    activity,
    eligible,
    registered,
    membership,
    operation_key,
}: {
    activity: ActivitySummary;
    eligible: boolean;
    registered: boolean;
    membership: MembershipSummary;
    operation_key: string;
}) {
    const form = useForm({ operation_key });
    const [open, setOpen] = useState(false);
    const confirmed = activity.own_registration?.status === 'Confirmed';
    const cancelled = activity.own_registration?.status === 'Cancelled';
    const available =
        eligible &&
        activity.accepting_registrations &&
        activity.capacity.remaining > 0 &&
        !confirmed &&
        !cancelled;
    return (
        <MemberShell title="活动详情">
            <MemberLink href="/member/activities">返回会员活动</MemberLink>
            <ActivityCard activity={activity} detail />
            <Panel title="我的报名">
                <FormErrors errors={form.errors} />
                {confirmed ? (
                    <p role="status" className="text-xl font-semibold">
                        您已确认报名。确认记录已保存。
                    </p>
                ) : cancelled ? (
                    <p className="text-lg">
                        您的报名已取消，不能自行重新确认。
                    </p>
                ) : (
                    <>
                        <p className="text-lg">
                            {!registered ||
                            membership.member_status !== 'Active'
                                ? '当前账户状态无法报名，请联系工作人员。'
                                : !eligible
                                  ? '此活动仅限当前符合资格的 VIP 会员报名。'
                                  : '您目前符合 VIP 报名条件，提交时将重新核实。'}
                        </p>
                        <p className="text-lg">
                            资格预览日期：{membership.as_of_date}
                            （奥克兰）。本页不预留名额。
                        </p>
                    </>
                )}
                {available && (
                    <ConfirmationDialog
                        open={open}
                        onOpenChange={setOpen}
                        title="确认活动报名"
                        description={`您将为自己报名「${activity.title}」。提交时将重新核实资格和剩余名额。`}
                        trigger={
                            <Button
                                className="min-h-12 px-6 text-lg"
                                disabled={form.processing}
                            >
                                确认我的报名
                            </Button>
                        }
                        processing={form.processing}
                        onConfirm={() => {
                            setOpen(false);
                            form.post(
                                `/member/activities/${activity.id}/confirm`,
                            );
                        }}
                    />
                )}
                <p className="mt-4 text-lg">如需取消报名，请联系工作人员。</p>
            </Panel>
            <MemberLink href="/member/activities?group=history">
                查看我的活动记录
            </MemberLink>
            <MemberLink href="/member/notifications">查看我的消息</MemberLink>
        </MemberShell>
    );
}
