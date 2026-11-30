import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { Fragment, useState } from 'react';
import { LogOut, Menu, UserRound } from 'lucide-react';
import { AdminNavigation } from '@/components/admin/admin-navigation';
import { Navigation } from '@/components/application/navigation';
import { PageFeedback } from '@/components/application/page-feedback';
import { Button } from '@/components/ui/button';
import {
    Breadcrumb,
    BreadcrumbItem,
    BreadcrumbLink,
    BreadcrumbList,
    BreadcrumbPage,
    BreadcrumbSeparator,
} from '@/components/ui/breadcrumb';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import { adminBreadcrumbs } from '@/lib/admin-navigation';
import type { ShellProps } from './application-shell';
import '../../css/admin-shell.css';

function Brand({ onNavigate }: { onNavigate?: () => void }) {
    return (
        <Link
            href="/admin"
            className="flex min-h-11 items-center gap-3 rounded-lg focus-visible:outline-2 focus-visible:outline-teal-700"
            aria-label="旅程会员平台 管理首页"
            onClick={onNavigate}
        >
            <img
                src="/images/branding/platform-mark.svg"
                alt=""
                width={48}
                height={48}
                className="size-12 shrink-0 rounded-lg object-contain"
            />
            <span>
                <span className="block text-base font-semibold tracking-tight text-slate-900">
                    旅程会员平台
                </span>
                <span className="block text-xs text-slate-500">
                    运营管理工作台
                </span>
            </span>
        </Link>
    );
}

function AccountArea() {
    const form = useForm({});
    return (
        <div className="border-t border-stone-200 p-4">
            <div className="mb-2 flex items-center gap-2 px-2 text-sm text-slate-600">
                <UserRound aria-hidden="true" className="size-4" />
                操作员账户
            </div>
            <form
                onSubmit={(event) => {
                    event.preventDefault();
                    form.post('/admin/logout');
                }}
                aria-busy={form.processing}
            >
                <Button
                    type="submit"
                    variant="ghost"
                    className="min-h-11 w-full justify-start text-slate-600"
                    disabled={form.processing}
                >
                    <LogOut aria-hidden="true" />
                    {form.processing ? '正在退出…' : '退出登录'}
                </Button>
            </form>
        </div>
    );
}

// Presentation only: existing server authorization remains authoritative.
export default function AdminLayout({
    title,
    children,
    navigation = [],
}: ShellProps) {
    const { url } = usePage();
    const [open, setOpen] = useState(false);
    const crumbs = adminBreadcrumbs(url, title);
    return (
        <div className="admin-shell min-h-screen bg-stone-50 text-slate-900">
            <Head title={title} />
            <a
                href="#main-content"
                className="sr-only focus:not-sr-only focus:fixed focus:top-2 focus:left-2 focus:z-[60] focus:rounded-lg focus:bg-white focus:p-3 focus:text-teal-900 focus:shadow-lg"
            >
                跳至主要内容
            </a>
            <aside
                aria-label="桌面管理导航"
                className="fixed inset-y-0 left-0 z-30 hidden w-60 flex-col border-r border-stone-200 bg-white lg:flex"
            >
                <div className="border-b border-stone-100 px-5 py-5">
                    <Brand />
                </div>
                <div className="min-h-0 flex-1 overflow-y-auto">
                    <AdminNavigation url={url} />
                </div>
                <AccountArea />
            </aside>
            <div className="min-w-0 lg:pl-60">
                <header className="border-b border-stone-200 bg-white">
                    <div className="mx-auto flex max-w-screen-2xl items-center gap-3 px-4 py-3 sm:px-6 lg:px-8">
                        <Sheet open={open} onOpenChange={setOpen}>
                            <SheetTrigger asChild>
                                <Button
                                    variant="outline"
                                    size="icon"
                                    className="size-11 shrink-0 lg:hidden"
                                    aria-label="打开管理导航"
                                >
                                    <Menu aria-hidden="true" />
                                </Button>
                            </SheetTrigger>
                            <SheetContent
                                side="left"
                                closeLabel="关闭管理导航"
                                className="admin-shell w-[min(20rem,90vw)] gap-0 border-stone-200 bg-white text-slate-900"
                            >
                                <SheetHeader className="border-b border-stone-100 p-5 pr-12">
                                    <SheetTitle className="sr-only">
                                        旅程会员平台
                                    </SheetTitle>
                                    <SheetDescription className="sr-only">
                                        运营管理导航
                                    </SheetDescription>
                                    <Brand onNavigate={() => setOpen(false)} />
                                </SheetHeader>
                                <div className="min-h-0 flex-1 overflow-y-auto">
                                    <AdminNavigation
                                        url={url}
                                        onNavigate={() => setOpen(false)}
                                    />
                                </div>
                                <AccountArea />
                            </SheetContent>
                        </Sheet>
                        <Breadcrumb aria-label="面包屑导航" className="min-w-0">
                            <BreadcrumbList>
                                {crumbs.map((crumb, index) => (
                                    <Fragment key={`${crumb.label}-${index}`}>
                                        {index > 0 && <BreadcrumbSeparator />}
                                        <BreadcrumbItem>
                                            {crumb.href ? (
                                                <BreadcrumbLink asChild>
                                                    <Link
                                                        href={crumb.href}
                                                        className="rounded py-2 focus-visible:outline-2 focus-visible:outline-teal-700"
                                                    >
                                                        {crumb.label}
                                                    </Link>
                                                </BreadcrumbLink>
                                            ) : (
                                                <BreadcrumbPage>
                                                    {crumb.label}
                                                </BreadcrumbPage>
                                            )}
                                        </BreadcrumbItem>
                                    </Fragment>
                                ))}
                            </BreadcrumbList>
                        </Breadcrumb>
                    </div>
                </header>
                <main
                    id="main-content"
                    tabIndex={-1}
                    className="mx-auto w-full max-w-screen-2xl min-w-0 space-y-6 px-4 py-6 sm:px-6 lg:px-8 lg:py-8"
                >
                    <h1 className="text-2xl font-semibold tracking-tight break-words sm:text-3xl">
                        {title}
                    </h1>
                    {navigation.length > 0 && (
                        <Navigation items={navigation} label="页面导航" />
                    )}
                    <PageFeedback />
                    <div className="min-w-0 space-y-6 rounded-xl border border-stone-200 bg-white p-4 shadow-xs sm:p-6">
                        {children}
                    </div>
                </main>
            </div>
        </div>
    );
}
