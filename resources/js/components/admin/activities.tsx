import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { CatalogShell, catalogLink } from './catalog';
export function ActivityShell({
    title,
    children,
}: {
    title: string;
    children: ReactNode;
}) {
    return (
        <CatalogShell title={title}>
            <nav aria-label="活动导航">
                <Link className={catalogLink} href="/admin/activities">
                    活动列表
                </Link>
            </nav>
            {children}
        </CatalogShell>
    );
}
