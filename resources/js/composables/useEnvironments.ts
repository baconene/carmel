import { router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { EnvironmentSummary } from '@/types/environment';
import type { IwsEnvironment, KeyValue } from '@/types/iws';

const BASE = '/settings/environments';

export class EnvironmentApiError extends Error {
    constructor(
        message: string,
        public status: number,
        public errors: Record<string, string[]> = {},
    ) {
        super(message);
    }
}

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

async function request<T>(method: string, path: string, body?: unknown) {
    const response = await fetch(BASE + path, {
        method,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrfToken(),
        },
        body: body === undefined ? undefined : JSON.stringify(body),
    });

    const data = await response.json().catch(() => ({}));

    if (!response.ok) {
        throw new EnvironmentApiError(
            data?.message ?? `Request failed (${response.status})`,
            response.status,
            data?.errors ?? {},
        );
    }

    return data as T;
}

/** Connection settings edited in Settings > Environments (no variables). */
export type EnvironmentPayload = {
    name: string;
    base_url: string;
    username: string | null;
    password?: string | null;
    clear_password?: boolean;
    verify_ssl: boolean;
    timeout_seconds: number;
    default_headers: KeyValue | null;
    notes: string | null;
    is_default: boolean;
    is_production: boolean;
};

/**
 * The global CCS environment: which one the user is working against (shared
 * on every page) and the Settings API to manage them.
 */
export function useEnvironments() {
    const page = usePage();

    const current = computed<EnvironmentSummary | null>(
        () => page.props.environment?.current ?? null,
    );
    const options = computed<EnvironmentSummary[]>(
        () => page.props.environment?.options ?? [],
    );

    /** Switch the current environment; every page's shared props refresh. */
    function activate(id: number, onSuccess?: () => void) {
        router.put(
            `${BASE}/active`,
            { environment_id: id },
            { preserveScroll: true, preserveState: true, onSuccess },
        );
    }

    /** Refresh the header after environments were added/changed/removed. */
    function refreshShared() {
        router.reload({ only: ['environment'] });
    }

    return {
        current,
        options,
        activate,
        refreshShared,
        save: (id: number | null, payload: EnvironmentPayload) =>
            id
                ? request<IwsEnvironment>('PUT', `/${id}`, payload)
                : request<IwsEnvironment>('POST', '', payload),
        remove: (id: number) => request('DELETE', `/${id}`),
    };
}
