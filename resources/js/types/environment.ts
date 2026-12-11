/** A CCS environment as shown in the header and other screens. */
export type EnvironmentSummary = {
    id: number;
    name: string;
    base_url: string;
    is_production: boolean;
    is_default: boolean;
};

/** Shared on every authenticated page (HandleInertiaRequests). */
export type EnvironmentState = {
    current: EnvironmentSummary | null;
    options: EnvironmentSummary[];
};
