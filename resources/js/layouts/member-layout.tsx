import { Head, Link, useForm } from '@inertiajs/react';
import { useMemberLanguage } from '@/components/member/language';
import { PageFeedback } from '@/components/application/page-feedback';
import type { ShellProps } from './application-shell';
import '@/styles/member-portal.css';

const subtitles: Record<string, string> = {
    会员首页: 'Your travel membership',
    探索旅程: 'Explore Tours',
    会员资格: 'Membership',
    会员活动: 'Member Activities',
    我的小太阳: 'My Suns',
    我的旅程: 'My Trips',
    个人资料: 'Personal Profile',
};
export default function MemberLayout({
    title,
    children,
    navigation = [],
    unreadCount,
    publicCatalog = false,
}: ShellProps & { unreadCount?: number; publicCatalog?: boolean }) {
    const logout = useForm({});
    const { t, locale, setLocale } = useMemberLanguage();
    const pageTitle = locale === 'en' ? (subtitles[title] ?? title) : title;
    return (
        <div className="member-portal min-h-screen bg-background text-foreground">
            <Head title={pageTitle} />
            <a
                href="#member-content"
                className="sr-only z-50 rounded-lg bg-[#11766D] p-3 text-white focus:not-sr-only focus:fixed focus:top-3 focus:left-3"
            >
                {t('跳至主要内容', 'Skip to content')}
            </a>
            <header className="border-b border-border bg-white">
                <div className="mx-auto flex max-w-[1200px] flex-wrap items-center justify-between gap-4 px-5 py-4 sm:px-8 xl:flex-nowrap">
                    <Link
                        href={publicCatalog ? '/tours' : '/member'}
                        className="flex min-h-11 items-center gap-3 rounded-lg focus-visible:outline-2 focus-visible:outline-teal-700"
                    >
                        <img
                            src="/images/branding/platform-mark.svg"
                            alt=""
                            className="size-10 rounded-xl bg-white object-contain"
                        />
                        <span>
                            <span className="block text-lg font-semibold tracking-wide">
                                旅程会员平台
                            </span>
                            <span className="block text-xs text-muted-foreground">
                                {t('旅行 · 会员', 'Travel · Membership')}
                            </span>
                        </span>
                    </Link>
                    {navigation.length > 0 && (
                        <nav
                            aria-label={
                                publicCatalog
                                    ? t('旅程导航', 'Tour navigation')
                                    : t('会员导航', 'Member navigation')
                            }
                            className="order-3 w-full xl:order-none xl:w-auto"
                        >
                            <ul className="flex flex-wrap gap-1">
                                {navigation.map((item) => (
                                    <li key={item.href}>
                                        <Link
                                            href={item.href}
                                            aria-current={
                                                item.active ? 'page' : undefined
                                            }
                                            className={`inline-flex min-h-11 items-center rounded-lg px-2.5 py-2 text-sm font-medium whitespace-nowrap transition-colors focus-visible:outline-2 focus-visible:outline-teal-700 ${item.active ? 'bg-teal-50 text-teal-800 ring-1 ring-teal-200' : 'text-foreground underline-offset-4 hover:text-teal-800 hover:underline'}`}
                                        >
                                            {item.label}
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        </nav>
                    )}
                    <label className="shrink-0 text-sm">
                        <span className="sr-only">{t('语言', 'Language')}</span>
                        <select
                            aria-label={t('语言', 'Language')}
                            value={locale}
                            onChange={(e) =>
                                setLocale(e.target.value === 'en' ? 'en' : 'zh')
                            }
                            className="min-h-11 rounded-lg border border-border bg-white px-2 text-foreground"
                        >
                            <option value="zh">中文</option>
                            <option value="en">English</option>
                        </select>
                    </label>
                </div>
            </header>
            <main
                id="member-content"
                tabIndex={-1}
                className="mx-auto w-full max-w-[1200px] space-y-8 px-5 py-8 sm:px-8 sm:py-10"
            >
                <div className="space-y-1">
                    <h1 className="text-[28px] leading-tight font-semibold tracking-tight sm:text-[32px]">
                        {pageTitle}
                    </h1>
                </div>
                <PageFeedback />
                {children}
            </main>
            <footer className="mx-auto flex w-full max-w-[1200px] flex-col gap-4 border-t border-border px-5 py-6 text-sm text-muted-foreground sm:flex-row sm:items-center sm:justify-between sm:px-8">
                <p>
                    {t(
                        '旅程会员平台 · 让每一次出发，都值得期待。',
                        'TMP · Make every journey count.',
                    )}
                </p>
                {!publicCatalog && (
                    <div className="flex flex-wrap items-center gap-2">
                        <Link
                            href="/member/notifications"
                            className="inline-flex min-h-11 items-center gap-2 rounded-lg px-3 font-medium text-foreground hover:bg-muted"
                        >
                            {t('通知', 'Notifications')}
                            {unreadCount !== undefined && (
                                <span className="rounded-full bg-teal-100 px-2.5 py-0.5 text-sm font-semibold text-teal-900">
                                    {t('未读', 'Unread')} {unreadCount}
                                </span>
                            )}
                        </Link>
                        <form
                            onSubmit={(event) => {
                                event.preventDefault();
                                logout.post('/logout');
                            }}
                        >
                            <button
                                disabled={logout.processing}
                                className="min-h-11 rounded-lg px-3 font-medium text-foreground hover:bg-muted disabled:opacity-60"
                            >
                                {logout.processing
                                    ? t('正在退出…', 'Signing out…')
                                    : t('退出登录', 'Log out')}
                            </button>
                        </form>
                    </div>
                )}
            </footer>
        </div>
    );
}
