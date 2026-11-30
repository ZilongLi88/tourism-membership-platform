import { Link } from '@inertiajs/react';
import type { CatalogPage } from '@/types/catalog';
import { useMemberLanguage } from './language';
export function MemberPagination({
    pagination,
}: {
    pagination: CatalogPage<unknown>['pagination'];
}) {
    const { t } = useMemberLanguage();
    return (
        <nav
            aria-label={t('分页', 'Pagination')}
            className="flex flex-wrap items-center justify-between gap-3 text-sm"
        >
            <p className="text-muted-foreground">
                {t('页码', 'Page')} {pagination.page} / {pagination.last_page} ·{' '}
                {t('共', 'Total')} {pagination.total}
            </p>
            <div className="flex gap-2">
                {pagination.previous && (
                    <Link
                        className="inline-flex min-h-11 items-center rounded-lg border px-4 hover:bg-muted"
                        href={pagination.previous}
                    >
                        {t('上一页', 'Previous')}
                    </Link>
                )}
                {pagination.next && (
                    <Link
                        className="inline-flex min-h-11 items-center rounded-lg border px-4 hover:bg-muted"
                        href={pagination.next}
                    >
                        {t('下一页', 'Next')}
                    </Link>
                )}
            </div>
        </nav>
    );
}
