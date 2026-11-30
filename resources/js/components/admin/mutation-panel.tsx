import { useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { ConfirmationDialog } from '@/components/application/confirmation-dialog';
import { FormErrors } from '@/components/application/form-feedback';
import { Button } from '@/components/ui/button';
export const adminInput =
    'mt-2 block min-h-11 w-full rounded border bg-background px-3 py-2';
export function MutationPanel({
    title,
    description,
    processing,
    errors,
    onSend,
    children,
}: {
    title: string;
    description: string;
    processing: boolean;
    errors: Record<string, string>;
    onSend: () => void;
    children?: ReactNode;
}) {
    const [open, setOpen] = useState(false);
    const ref = useRef<HTMLFormElement>(null);
    return (
        <form
            ref={ref}
            aria-busy={processing}
            className="space-y-4 rounded-lg border-2 p-5"
            onSubmit={(e) => {
                e.preventDefault();
                setOpen(true);
            }}
        >
            <h2 className="text-xl font-semibold">{title}</h2>
            <fieldset disabled={processing} className="space-y-4">
                {children}
            </fieldset>
            <FormErrors errors={errors} />
            <ConfirmationDialog
                open={open}
                onOpenChange={setOpen}
                title={`确认${title}`}
                description={description}
                trigger={
                    <Button
                        type="button"
                        className="min-h-11"
                        disabled={processing}
                        onClick={(e) => {
                            if (!ref.current?.reportValidity())
                                e.preventDefault();
                        }}
                    >
                        核对并{title}
                    </Button>
                }
                processing={processing}
                onConfirm={() => {
                    if (ref.current?.reportValidity()) {
                        setOpen(false);
                        onSend();
                    }
                }}
            />
        </form>
    );
}
