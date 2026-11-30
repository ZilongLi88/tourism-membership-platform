export function activityStatus(s: string) {
    return (
        (
            {
                Draft: '草稿',
                Published: '已发布',
                Archived: '已归档',
                Cancelled: '已取消',
                Pending: '待确认',
                Confirmed: '已确认',
            } as Record<string, string>
        )[s] ?? s
    );
}
