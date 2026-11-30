import { usePage } from '@inertiajs/react';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { FormErrors } from '@/components/application/form-feedback';
import type { ApplicationPageProps } from '@/types/application';

export function PageFeedback() {
    const { status, applicationError, errors } =
        usePage<ApplicationPageProps>().props;
    return (
        <div className="space-y-3">
            {status && (
                <Alert
                    role={
                        status.kind === 'error' || status.kind === 'warning'
                            ? 'alert'
                            : 'status'
                    }
                >
                    <AlertDescription>{status.message}</AlertDescription>
                </Alert>
            )}
            {applicationError && (
                <Alert>
                    <AlertTitle>操作提示</AlertTitle>
                    <AlertDescription>
                        <p>{applicationError.message}</p>
                        {applicationError.request_id && (
                            <p className="text-xs break-all">
                                请求参考：{applicationError.request_id}
                            </p>
                        )}
                    </AlertDescription>
                </Alert>
            )}
            <FormErrors
                errors={errors}
                omitMessage={applicationError?.message}
            />
        </div>
    );
}
