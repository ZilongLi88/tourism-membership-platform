import { usePage } from '@inertiajs/react';
import { useMemberLanguage } from './language';
import type { NavigationItem } from '@/types/application';

export function useMemberNavigation(): NavigationItem[] {
    const { t } = useMemberLanguage();
    const path =
        new URL(usePage().url, 'http://local.invalid').pathname.replace(
            /\/$/,
            '',
        ) || '/';
    const items = [
        { href: '/member', label: t('首页', 'Home') },
        { href: '/tours', label: t('探索旅程', 'Explore Tours') },
        { href: '/member/trips', label: t('我的旅程', 'My Trips') },
        { href: '/member/membership', label: t('会员资格', 'Membership') },
        { href: '/member/suns', label: t('小太阳', 'Suns') },
        { href: '/member/profile', label: t('个人资料', 'Profile') },
        { href: '/member/activities', label: t('会员活动', 'Activities') },
        { href: '/member/notifications', label: t('通知', 'Inbox') },
    ];
    const active = items.findIndex(
        (item) =>
            path === item.href ||
            (item.href !== '/member' && path.startsWith(item.href + '/')),
    );
    return items.map((item, index) => ({ ...item, active: index === active }));
}
