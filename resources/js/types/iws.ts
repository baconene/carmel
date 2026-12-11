export type KeyValue = Record<string, string>;

export type UrlStyle = 'rest_v2' | 'rest_v1' | 'soap' | 'custom';

export type HttpMethod = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';

export type AssertionType =
    | 'status'
    | 'duration_max'
    | 'body_contains'
    | 'body_not_contains'
    | 'json_path_exists'
    | 'json_path_equals'
    | 'json_path_not_equals'
    | 'header_exists'
    | 'xml_contains';

export interface Assertion {
    type: AssertionType;
    target?: string | null;
    expected?: string | null;
}

export interface AssertionResult {
    type: AssertionType;
    target: string | null;
    expected: string | null;
    actual: string | null;
    passed: boolean;
    message: string;
}

export interface IwsEnvironment {
    id: number;
    name: string;
    base_url: string;
    username: string | null;
    has_password: boolean;
    verify_ssl: boolean;
    timeout_seconds: number;
    variables: KeyValue | null;
    default_headers: KeyValue | null;
    notes: string | null;
    is_default: boolean;
    is_production: boolean;
}

export interface IwsTestCase {
    id: number;
    iws_service_id: number;
    name: string;
    operation_name: string | null;
    http_method: HttpMethod;
    operation_uri: string | null;
    path_params: KeyValue | null;
    query_params: KeyValue | null;
    headers: KeyValue | null;
    content_type: string | null;
    body: string | null;
    assertions: Assertion[] | null;
    is_mutating: boolean;
    description: string | null;
    order: number;
}

export interface IwsService {
    id: number;
    in_svc_name: string;
    description: string | null;
    web_service_class: 'REST' | 'SOAP';
    url_style: UrlStyle;
    owner_uri: string | null;
    resource_category_uri: string | null;
    uri_component: string | null;
    custom_path: string | null;
    notes: string | null;
    computed_path: string;
    test_cases: IwsTestCase[];
}

export interface IwsRunSummary {
    id: number;
    iws_test_case_id: number | null;
    iws_environment_id: number | null;
    http_method: HttpMethod;
    url: string;
    status_code: number | null;
    duration_ms: number | null;
    passed: boolean;
    error: string | null;
    created_at: string;
    test_case?: { id: number; name: string } | null;
    environment?: { id: number; name: string } | null;
}

export interface IwsRun extends IwsRunSummary {
    request_headers: KeyValue | null;
    request_body: string | null;
    response_headers: KeyValue | null;
    response_body: string | null;
    assertion_results: AssertionResult[] | null;
}

export interface IwsPreview {
    method: HttpMethod;
    url: string;
    template_url: string;
    headers: KeyValue;
    body: string | null;
    unresolved: string[];
}

export interface IwsBootstrap {
    environments: IwsEnvironment[];
    current_environment_id: number | null;
    services: IwsService[];
    runs: IwsRunSummary[];
    meta: {
        url_styles: UrlStyle[];
        methods: HttpMethod[];
        assertion_types: AssertionType[];
    };
}

/** Editable copy of a test case (id null = not saved yet). */
export type TestCaseDraft = Omit<IwsTestCase, 'id' | 'order'> & {
    id: number | null;
    order?: number;
};
