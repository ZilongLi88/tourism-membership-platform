export type RefundItem = {
    id: string;
    payment_id: string;
    participant_id: string;
    traveler: string;
    authorized: string;
    actual: string | null;
    status: string;
    reason: string;
    authorizer: string;
    authorized_at: { label: string };
    executed_at: { label: string } | null;
    execution_instant: string | null;
    reference: string | null;
    review_required: boolean;
    review_note: string | null;
};
export type RefundPayment = {
    id: string;
    amount: string;
    payer: string | null;
    received_at: { label: string };
    available_source: string;
};
