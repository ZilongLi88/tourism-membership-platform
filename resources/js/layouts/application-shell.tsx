import { Head, Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { Navigation } from '@/components/application/navigation';
import { PageFeedback } from '@/components/application/page-feedback';
import type { ApplicationPageProps, NavigationItem } from '@/types/application';

export interface ShellProps {
    children: ReactNode;
    title: string;
    navigation?: NavigationItem[];
}

export function ApplicationShell({
    children,
    title,
    navigation = [],
    portalLabel,
}: ShellProps & { portalLabel?: string }) {
    const {
        name,
        auth,
        navigation: destinations,
    } = usePage<ApplicationPageProps>().props;
    return (
        <div className="min-h-screen bg-background text-foreground">
            <Head title={title} />
            <a
                href="#main-content"
                className="sr-only rounded bg-background p-3 focus:not-sr-only focus:fixed focus:top-2 focus:left-2 focus:z-50"
            >
                跳至主要内容
            </a>
            <header className="border-b">
                <div className="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-3 px-4 py-4 sm:px-6">
                    <p className="font-semibold">{name}</p>
                    {portalLabel && <p>{portalLabel}</p>}
                    {auth.authenticated &&
                        (auth.principal.type === 'customer' &&
                        destinations?.memberHome ? (
                            <Link
                                href={destinations.memberHome}
                                className="inline-flex min-h-11 items-center rounded-md px-3 text-sm text-teal-700 underline-offset-4 hover:underline focus-visible:outline-2 dark:text-teal-200"
                            >
                                会员账户 / Member Account
                            </Link>
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                {auth.principal.type === 'customer'
                                    ? '会员账户'
                                    : '操作员账户'}
                            </p>
                        ))}
                    <Navigation items={navigation} />
                </div>
            </header>
            <main
                id="main-content"
                tabIndex={-1}
                className="mx-auto w-full max-w-6xl space-y-6 px-4 py-6 sm:px-6 sm:py-8"
            >
                <h1 className="text-2xl font-semibold break-words">{title}</h1>
                <PageFeedback />
                {children}
            </main>
        </div>
    );
}
