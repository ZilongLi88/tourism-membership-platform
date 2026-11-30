import { Head } from '@inertiajs/react';
import { ErrorState } from '@/components/application/states';
import type { SafeApplicationError } from '@/types/application';

// Terminal responses intentionally have no account/domain shared props.
export default function ApplicationErrorPage({
    outcome,
}: {
    outcome: SafeApplicationError;
}) {
    return (
        <main className="mx-auto min-h-screen max-w-2xl space-y-4 px-4 py-12 sm:px-6">
            <Head title="请求未完成" />
            <h1 className="text-2xl font-semibold">请求未完成</h1>
            <ErrorState title="操作提示" description={outcome.message} />
            {outcome.request_id && (
                <p className="text-sm break-all text-muted-foreground">
                    请求参考：{outcome.request_id}
                </p>
            )}
        </main>
    );
}
