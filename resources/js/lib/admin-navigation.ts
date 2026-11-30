type AdminNavItem = {
    href: string;
    label: string;
    icon:
        | 'home'
        | 'inbox'
        | 'map'
        | 'calendar'
        | 'bookings'
        | 'plus'
        | 'users'
        | 'activity'
        | 'settings';
};

export const adminNavigation: { label: string; items: AdminNavItem[] }[] = [
    {
        label: '工作台',
        items: [
            { href: '/admin', label: '管理首页', icon: 'home' },
            { href: '/admin/inbox', label: '运营待核查', icon: 'inbox' },
        ],
    },
    {
        label: '日常运营',
        items: [
            { href: '/admin/tours', label: '行程目录', icon: 'map' },
            { href: '/admin/departures', label: '出发班次', icon: 'calendar' },
            { href: '/admin/bookings', label: '预订管理', icon: 'bookings' },
            { href: '/admin/bookings/create', label: '创建预订', icon: 'plus' },
        ],
    },
    {
        label: '客户与活动',
        items: [
            { href: '/admin/customers', label: '客户资料', icon: 'users' },
            { href: '/admin/activities', label: 'VIP 活动', icon: 'activity' },
        ],
    },
    {
        label: '系统管理',
        items: [
            { href: '/admin/settings', label: '系统设置', icon: 'settings' },
        ],
    },
];

export function adminPath(url: string): string {
    return url.split(/[?#]/)[0].replace(/\/+$/, '') || '/';
}

export function activeAdminDestination(url: string): string | undefined {
    const path = adminPath(url);
    return adminNavigation
        .flatMap((group) => group.items)
        .filter(
            ({ href }) =>
                path === href ||
                (href !== '/admin' && path.startsWith(href + '/')),
        )
        .sort((a, b) => b.href.length - a.href.length)[0]?.href;
}

export function customerSectionActive(url: string, base: string): boolean {
    const path = adminPath(url);
    if (base.endsWith('/membership') && path === base + '/manage') return false;
    return path === base || path.startsWith(base + '/');
}

export function adminBreadcrumbs(
    url: string,
    title: string,
): { label: string; href?: string }[] {
    const path = adminPath(url);
    if (path === '/admin') return [{ label: title }];
    const crumbs: { label: string; href?: string }[] = [
        { label: '管理首页', href: '/admin' },
    ];
    const module = adminNavigation
        .flatMap((group) => group.items)
        .find(
            ({ href }) =>
                href !== '/admin' &&
                href !== '/admin/bookings/create' &&
                path.startsWith(href + '/'),
        );
    if (module) {
        crumbs.push({ label: module.label, href: module.href });
        const parts = path.split('/');
        const id = parts[3];
        // Only create known detail-route links; never expose IDs as breadcrumb labels.
        if (parts.length > 4 && /^[0-9a-f]{8}-[0-9a-f-]{27}$/i.test(id)) {
            const labels: Record<string, string> = {
                customers: '客户概览',
                bookings: '预订详情',
                departures: '班次详情',
                tours: '行程详情',
                activities: '活动详情',
            };
            const label = labels[parts[2]];
            if (label) crumbs.push({ label, href: `${module.href}/${id}` });
        }
    }
    crumbs.push({ label: title });
    return crumbs;
}
