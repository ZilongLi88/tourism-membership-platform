import { Link } from '@inertiajs/react';
import { EmptyState } from '@/components/application/states';
import { CatalogPagination } from '@/components/catalog/catalog';
import { MemberShell, MemberLink, Panel } from '@/components/member/portal';
import type { CatalogPage } from '@/types/catalog';
import type { InboxItem } from '@/types/community';
export default function Notifications({
    inbox,
    filter,
}: {
    inbox: CatalogPage<InboxItem>;
    filter: 'all' | 'unread';
}) {
    return (
        <MemberShell title="站内通知">
            <nav aria-label="通知筛选" className="flex gap-3">
                {[
                    { value: 'all', label: '全部通知' },
                    { value: 'unread', label: '未读通知' },
                ].map((item) => (
                    <Link
                        key={item.value}
                        href={`/member/notifications?filter=${item.value}`}
                        aria-current={
                            filter === item.value ? 'page' : undefined
                        }
                        className={`inline-flex min-h-12 items-center rounded-xl border px-5 text-lg ${filter === item.value ? 'bg-teal-950 text-white' : 'hover:bg-muted'}`}
                    >
                        {item.label}
                    </Link>
                ))}
            </nav>
            {inbox.items.length ? (
                <div className="space-y-5">
                    {inbox.items.map((item) => (
                        <Panel key={item.id} title={item.title}>
                            <p className="text-lg font-semibold">
                                {item.read_at ? '已读' : '未读'}
                            </p>
                            <p className="text-lg leading-relaxed">
                                {item.message}
                            </p>
                            <time
                                className="block text-muted-foreground"
                                dateTime={item.created_at.iso}
                            >
                                {item.created_at.label}
                            </time>
                            <MemberLink
                                href={`/member/notifications/${item.id}`}
                            >
                                查看通知
                            </MemberLink>
                        </Panel>
                    ))}
                </div>
            ) : (
                <EmptyState
                    title="暂无通知"
                    description="新的站内通知会显示在这里。"
                />
            )}
            <CatalogPagination pagination={inbox.pagination} />
        </MemberShell>
    );
}
