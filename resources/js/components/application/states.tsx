import type { ReactNode } from 'react';
import {
    Card,
    CardContent,
    CardHeader,
    CardDescription,
} from '@/components/ui/card';
import { Alert, AlertDescription } from '@/components/ui/alert';

interface StateProps {
    title: string;
    description?: string;
    action?: ReactNode;
}

export function EmptyState({ title, description, action }: StateProps) {
    return (
        <Card>
            <CardHeader>
                <h2 className="font-semibold">{title}</h2>
                {description && (
                    <CardDescription>{description}</CardDescription>
                )}
            </CardHeader>
            {action && <CardContent>{action}</CardContent>}
        </Card>
    );
}

export function ErrorState({ title, description, action }: StateProps) {
    return (
        <Alert>
            <div className="col-start-2">
                <h2 className="font-semibold">{title}</h2>
            </div>
            <AlertDescription>
                {description && <p>{description}</p>}
                {action}
            </AlertDescription>
        </Alert>
    );
}
