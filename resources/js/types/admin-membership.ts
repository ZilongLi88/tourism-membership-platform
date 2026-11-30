import type { AucklandInstant, MembershipSummary } from './member';
import type { AdminCustomer } from './admin-customers';
import type { CatalogPage } from './catalog';
export interface GrantView {
    id: string;
    authorized_at: AucklandInstant;
    stored_start: string;
    protected_from: string | null;
    exclusive_expiry: string;
    withdrawal_date: string | null;
    covers_today: boolean;
    expired: boolean;
    reason: string;
    operation_key: string | null;
}
export interface MembershipAdminProps {
    customer: AdminCustomer;
    membership: MembershipSummary;
    today: string;
    can_first_grant: boolean;
    grants: CatalogPage<GrantView>;
    operations: { grant: string | null; reevaluate: string };
}
export interface SettingVersion {
    id: string;
    value: string;
    version: number;
    effective_from: AucklandInstant;
    changed_at: AucklandInstant;
    reason: string;
}
export interface VipSettings {
    current: (SettingVersion & { operator_name: string }) | null;
    has_versions: boolean;
    versions: CatalogPage<SettingVersion & { operator_name: string }>;
    operation_key: string;
}
export interface SettingsProps {
    vip: VipSettings;
    setting_key: 'sun_nzd_value';
    current: {
        value: string;
        version: number;
        effective_from: AucklandInstant;
    } | null;
    versions: CatalogPage<SettingVersion>;
    operation_key: string;
}
export interface HistoricalFactInput {
    source_namespace: string;
    record_id: string;
    travel_date: string;
    source_type: 'historical_import' | 'manual_verified_history';
    evidence: string;
    participant_id: string;
}
export interface CorrectionFact {
    id: string;
    travel_date: string;
    participant_id: string | null;
    validity_status: 'Valid' | 'Invalid';
    source_type: string;
    source_reference: string;
    evidence: string | null;
    corrections: {
        at: AucklandInstant;
        reason: string;
        before: {
            travel_date: string;
            participant_id: string | null;
            validity_status: string;
        };
        after: {
            travel_date: string;
            participant_id: string | null;
            validity_status: string;
        };
        requires_review: boolean;
        impact_counts: Record<string, number>;
    }[];
}
