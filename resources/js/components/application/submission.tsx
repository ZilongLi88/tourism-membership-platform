import type { ComponentProps } from 'react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

export function SubmitButton({
    processing,
    children,
    disabled,
    busyLabel = '正在提交…',
    ...props
}: ComponentProps<typeof Button> & {
    processing: boolean;
    busyLabel?: string;
}) {
    return (
        <Button
            type="submit"
            {...props}
            disabled={disabled || processing}
            aria-busy={processing}
        >
            {processing && <Spinner aria-hidden="true" />}
            {processing ? busyLabel : children}
        </Button>
    );
}

export function LoadingState({ label = '正在加载…' }: { label?: string }) {
    return (
        <div
            role="status"
            aria-live="polite"
            className="flex items-center gap-2 py-4"
        >
            <Spinner aria-hidden="true" />
            {label}
        </div>
    );
}
