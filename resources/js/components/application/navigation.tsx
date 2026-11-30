import { Link } from '@inertiajs/react';
import type { NavigationItem } from '@/types/application';

// Callers supply already-authorized, existing local destinations. No role interpretation.
export function Navigation({
    items,
    label = '页面导航',
}: {
    items: NavigationItem[];
    label?: string;
}) {
    if (items.length === 0) return null;
    return (
        <nav aria-label={label}>
            <ul className="flex flex-wrap gap-2">
                {items.map((item) => (
                    <li key={item.href}>
                        <Link
                            href={item.href}
                            aria-current={item.active ? 'page' : undefined}
                            className="inline-flex min-h-11 items-center rounded-md px-3 underline-offset-4 hover:underline focus-visible:outline-2"
                        >
                            {item.label}
                        </Link>
                    </li>
                ))}
            </ul>
        </nav>
    );
}
