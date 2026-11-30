export type Portal = 'member' | 'admin';

export type PrincipalSummary =
    | { type: 'customer'; portal: 'member' }
    | { type: 'operator'; portal: 'admin' };

export type AuthSummary =
    | { authenticated: false; principal: null }
    | { authenticated: true; principal: PrincipalSummary };

export interface ApplicationStatus {
    kind: 'success' | 'info' | 'warning' | 'error';
    message: string;
}

// Public-safe Phase B metadata, not domain enums or client-side decision rules.
export interface SafeApplicationError {
    code: string;
    message: string;
    status: number;
    retryable: boolean;
    request_id: string | null;
}

export type ValidationMessages = Record<
    string,
    string | Record<string, string>
>;

export interface ApplicationPageProps extends Record<string, unknown> {
    navigation?: { catalog: string; memberHome: string | null };
    name: string;
    auth: AuthSummary;
    status: ApplicationStatus | null;
    applicationError: SafeApplicationError | null;
    errors: ValidationMessages;
}

export interface NavigationItem {
    label: string;
    href: string;
    active?: boolean;
}
