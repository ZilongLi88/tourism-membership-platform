import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import type { ValidationMessages } from '@/types/application';

export function FieldError({ id, message }: { id: string; message?: string }) {
    return message ? (
        <p id={id} className="text-sm text-destructive" role="alert">
            {message}
        </p>
    ) : null;
}

export function FormErrors({
    errors,
    omitMessage,
}: {
    errors: ValidationMessages;
    omitMessage?: string;
}) {
    const messages = [
        ...new Set(
            Object.values(errors).flatMap((value) =>
                typeof value === 'string' ? [value] : Object.values(value),
            ),
        ),
    ].filter((message) => message !== omitMessage);
    if (messages.length === 0) return null;

    return (
        <Alert>
            <AlertTitle>请检查填写内容</AlertTitle>
            <AlertDescription>
                <ul className="list-inside list-disc space-y-1">
                    {messages.map((message) => (
                        <li key={message}>{message}</li>
                    ))}
                </ul>
            </AlertDescription>
        </Alert>
    );
}
