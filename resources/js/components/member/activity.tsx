import { Panel, MemberLink } from './portal';
import type { ActivitySummary } from '@/types/community';
export function ActivityCard({
    activity,
    detail = false,
}: {
    activity: ActivitySummary;
    detail?: boolean;
}) {
    const labels = {
        Draft: '尚未发布',
        Published: '已发布',
        Archived: '已归档',
        Cancelled: '已取消',
    };
    const registration = {
        Pending: '待确认',
        Confirmed: '已确认',
        Cancelled: '已取消',
    };
    return (
        <Panel title={activity.title}>
            <p className="text-lg font-semibold">
                {labels[activity.publication_status]}
            </p>
            <p className="text-lg">
                <time dateTime={activity.starts_at.iso}>
                    {activity.starts_at.label}
                </time>
                {activity.ends_at && (
                    <>
                        <br />至{' '}
                        <time dateTime={activity.ends_at.iso}>
                            {activity.ends_at.label}
                        </time>
                    </>
                )}
            </p>
            <p className="text-lg">
                剩余名额：{activity.capacity.remaining} /{' '}
                {activity.capacity.total}
            </p>
            <p className="text-lg">
                {activity.accepting_registrations
                    ? activity.capacity.remaining > 0
                        ? '目前开放报名，提交时重新核实名额和资格。'
                        : '活动名额已满。'
                    : '目前不接受新报名；已有记录仍保留。'}
            </p>
            {activity.location && (
                <p className="text-lg">地点：{activity.location}</p>
            )}
            {activity.own_registration && (
                <div className="space-y-2 rounded-xl bg-muted p-4">
                    <p className="text-lg">
                        我的记录：
                        {registration[activity.own_registration.status]}
                    </p>
                    {activity.own_registration.confirmed_at && (
                        <>
                            <p>
                                确认时间：
                                {activity.own_registration.confirmed_at.label}
                            </p>
                            <p>
                                确认时会员资格：
                                {activity.own_registration
                                    .confirmed_membership_level === 'VIP'
                                    ? 'VIP'
                                    : '普通会员'}
                            </p>
                        </>
                    )}
                </div>
            )}
            {detail ? (
                <p className="text-lg leading-relaxed break-words whitespace-pre-wrap">
                    {activity.description ?? '暂无活动介绍。'}
                </p>
            ) : (
                <MemberLink href={`/member/activities/${activity.id}`}>
                    查看活动详情
                </MemberLink>
            )}
        </Panel>
    );
}
