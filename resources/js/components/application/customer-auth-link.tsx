import { Link } from '@inertiajs/react';

export function CustomerAuthLink({
    href,
    children,
}: {
    href: string;
    children: React.ReactNode;
}) {
    return (
        <Link
            href={href}
            className="flex min-h-12 w-full max-w-md flex-col gap-1 rounded-xl border border-teal-700 px-4 py-3 text-teal-700 underline-offset-4 hover:bg-teal-50 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 dark:text-teal-200 dark:hover:bg-teal-950"
        >
            {children}
        </Link>
    );
}
