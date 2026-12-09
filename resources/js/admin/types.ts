export type Admin = {
    id: string;
    name: string;
    email: string;
    role: string;
    role_label: string;
    abilities: string[];
};

export type AdminAlert = {
    id: string;
    title: string;
    body: string;
    path: string | null;
    read: boolean;
    created_at: string;
};

export type SharedProps = {
    auth: { admin: Admin | null };
    flash: {
        success?: string | null;
        error?: string | null;
        details?: string | null;
    };
    /** Website inquiries still marked New (sidebar badge). */
    newInquiries?: number;
    /** Own numbers and portfolio tokens the daily check found a problem with (sidebar badge). */
    ownNumberAlerts?: number;
    /** In-app alerts (the bell): latest ten and the unread count. */
    alerts?: { unread: number; items: AdminAlert[] };
    env: string;
    errors: Record<string, string>;
};

export type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    from: number | null;
    to: number | null;
    prev_page_url: string | null;
    next_page_url: string | null;
};

export type PlanOption = { id: string; label: string; plan_key: string };

export type PlanMixRow = {
    key: string;
    name: string;
    companies: number;
    trialing: number;
    mrr_minor: number;
};

export type Kpis = {
    companies: number;
    active: number;
    suspended: number;
    new_30d: number;
    trialing: number;
    paying: number;
    past_due: number;
    mrr_minor: number;
    users: number;
};

export type Tone = "good" | "warn" | "bad" | "info" | "brand" | "grey";
