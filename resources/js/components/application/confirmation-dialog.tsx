import { useRef } from 'react';
import type { ReactElement } from 'react';
import { Button } from '@/components/ui/button';
import { SubmitButton } from '@/components/application/submission';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';

interface ConfirmationProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description: string;
    trigger: ReactElement;
    onConfirm: () => void;
    processing?: boolean;
    destructive?: boolean;
    confirmLabel?: string;
    cancelLabel?: string;
}

export function ConfirmationDialog({
    open,
    onOpenChange,
    title,
    description,
    trigger,
    onConfirm,
    processing = false,
    destructive = false,
    confirmLabel = '确认',
    cancelLabel = '取消',
}: ConfirmationProps) {
    const cancel = useRef<HTMLButtonElement>(null);
    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                if (!processing) onOpenChange(next);
            }}
        >
            <DialogTrigger asChild>{trigger}</DialogTrigger>
            <DialogContent
                onOpenAutoFocus={(event) => {
                    event.preventDefault();
                    cancel.current?.focus();
                }}
            >
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <DialogClose asChild>
                        <Button
                            ref={cancel}
                            type="button"
                            variant="outline"
                            disabled={processing}
                        >
                            {cancelLabel}
                        </Button>
                    </DialogClose>
                    <SubmitButton
                        type="button"
                        variant={destructive ? 'destructive' : 'default'}
                        processing={processing}
                        onClick={onConfirm}
                    >
                        {confirmLabel}
                    </SubmitButton>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
