import type {
    IwsBootstrap,
    IwsEnvironment,
    IwsPreview,
    IwsRun,
    IwsRunSummary,
    IwsService,
    IwsTestCase,
    KeyValue,
    TestCaseDraft,
} from '@/types/iws';

const BASE = '/tools/iws-tester/api';

export class ApiError extends Error {
    constructor(
        message: string,
        public status: number,
        public errors: Record<string, string[]> = {},
        public requiresConfirmation = false,
    ) {
        super(message);
    }
}

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

async function request<T>(
    method: string,
    path: string,
    body?: unknown,
): Promise<T> {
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
        throw new ApiError(
            data?.message ?? `Request failed (${response.status})`,
            response.status,
            data?.errors ?? {},
            data?.requires_confirmation === true,
        );
    }

    return data as T;
}

type ServicePayload = Partial<
    Omit<IwsService, 'id' | 'computed_path' | 'test_cases'>
>;

export function useIwsApi() {
    return {
        bootstrap: () => request<IwsBootstrap>('GET', '/bootstrap'),

        // environments are managed in Settings > Environments; the tester
        // only edits each environment's {{variables}}
        saveVariables: (environmentId: number, variables: KeyValue | null) =>
            request<IwsEnvironment>(
                'PUT',
                `/environments/${environmentId}/variables`,
                { variables },
            ),

        saveService: (id: number | null, payload: ServicePayload) =>
            id
                ? request<IwsService>('PUT', `/services/${id}`, payload)
                : request<IwsService>('POST', '/services', payload),
        deleteService: (id: number) => request('DELETE', `/services/${id}`),
        runService: (id: number, environmentId: number) =>
            request<{
                total: number;
                passed: number;
                skipped: string[];
                runs: IwsRun[];
            }>('POST', `/services/${id}/run`, {
                environment_id: environmentId,
            }),

        saveTestCase: (draft: TestCaseDraft) => {
            const { id, ...payload } = draft;

            return id
                ? request<IwsTestCase>('PUT', `/test-cases/${id}`, payload)
                : request<IwsTestCase>('POST', '/test-cases', payload);
        },
        duplicateTestCase: (id: number) =>
            request<IwsTestCase>('POST', `/test-cases/${id}/duplicate`),
        deleteTestCase: (id: number) => request('DELETE', `/test-cases/${id}`),

        run: (
            environmentId: number,
            serviceId: number,
            draft: TestCaseDraft,
            confirmProductionWrite = false,
        ) =>
            request<IwsRun>('POST', '/run', {
                environment_id: environmentId,
                service_id: serviceId,
                test_case_id: draft.id,
                definition: draft,
                confirm_production_write: confirmProductionWrite,
            }),
        importOpenApi: (spec: string) =>
            request<{
                service: IwsService;
                services?: IwsService[];
                added: string[];
                base_url: string | null;
                variables: string[];
                environments: IwsEnvironment[];
            }>('POST', '/services/import-openapi', { spec }),
        preview: (
            environmentId: number | null,
            serviceId: number,
            draft: TestCaseDraft,
        ) =>
            request<IwsPreview>('POST', '/preview', {
                environment_id: environmentId,
                service_id: serviceId,
                definition: draft,
            }),
        runs: (testCaseId?: number | null) =>
            request<IwsRunSummary[]>(
                'GET',
                `/runs${testCaseId ? `?test_case_id=${testCaseId}` : ''}`,
            ),
        // call a GET link from a run's response on the same environment (new run)
        followLink: (
            runId: number,
            href: string,
            method: 'GET' | 'POST' = 'GET',
            fields: Record<string, string> = {},
        ) =>
            request<IwsRun>('POST', `/runs/${runId}/follow`, {
                href,
                method,
                fields,
            }),
        showRun: (id: number) => request<IwsRun>('GET', `/runs/${id}`),

        collectionUrl: (serviceId?: number) =>
            `${BASE}/export/postman/collection${serviceId ? `?service_id=${serviceId}` : ''}`,
        environmentUrl: (environmentId: number) =>
            `${BASE}/export/postman/environments/${environmentId}`,
    };
}
