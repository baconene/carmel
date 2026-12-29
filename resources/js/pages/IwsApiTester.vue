<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    CheckCircle2,
    ChevronDown,
    ChevronRight,
    Copy,
    Download,
    FilePlus2,
    PenLine,
    Pencil,
    Play,
    PlayCircle,
    Plus,
    Save,
    Settings2,
    Trash2,
    Upload,
    Webhook,
    X,
    XCircle,
} from '@lucide/vue';
import { computed, onMounted, ref, watch } from 'vue';
import AssertionEditor from '@/components/iws/AssertionEditor.vue';
import KeyValueEditor from '@/components/iws/KeyValueEditor.vue';
import ResponseViewer from '@/components/iws/ResponseViewer.vue';
import ServiceForm from '@/components/iws/ServiceForm.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useEnvironments } from '@/composables/useEnvironments';
import { ApiError, useIwsApi } from '@/composables/useIwsApi';
import { linkToDraft } from '@/lib/iwsLinks';
import type { ResponseLink } from '@/lib/iwsLinks';
import type {
    HttpMethod,
    IwsEnvironment,
    IwsPreview,
    IwsRun,
    IwsRunSummary,
    IwsService,
    IwsTestCase,
    KeyValue,
    TestCaseDraft,
} from '@/types/iws';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Carmel IWS API Tester', href: '/tools/iws-tester' },
        ],
    },
});

const api = useIwsApi();
// the environment is a global setting, chosen in the app header
const globalEnv = useEnvironments();

// ---- state ------------------------------------------------------------
const loading = ref(true);
const loadError = ref('');
const environments = ref<IwsEnvironment[]>([]);
const services = ref<IwsService[]>([]);
const runs = ref<IwsRunSummary[]>([]);

const view = ref<'tester' | 'variables' | 'history'>('tester');
const environmentId = computed<number | null>(
    () => globalEnv.current.value?.id ?? null,
);
const serviceId = ref<number | null>(null);
const expanded = ref<Record<number, boolean>>({});
const editingService = ref<IwsService | 'new' | null>(null);

const draft = ref<TestCaseDraft | null>(null);
const savedSnapshot = ref('');
const editorTab = ref<'params' | 'headers' | 'body' | 'assertions' | 'notes'>(
    'params',
);
const formErrors = ref<Record<string, string[]>>({});
const notice = ref('');

const running = ref(false);
const lastRun = ref<IwsRun | null>(null);
const preview = ref<IwsPreview | null>(null);
const suite = ref<{
    service: string;
    env: string;
    total: number;
    passed: number;
    skipped: string[];
    runs: IwsRun[];
} | null>(null);
const suiteRunning = ref(false);

// ---- request tabs ------------------------------------------------------
// The editor refs above always hold the active tab; other tabs keep a copy.
type EditorTab = 'params' | 'headers' | 'body' | 'assertions' | 'notes';
interface RequestTab {
    key: number;
    serviceId: number | null;
    draft: TestCaseDraft | null;
    savedSnapshot: string;
    lastRun: IwsRun | null;
    editorTab: EditorTab;
    notice: string;
}
let tabSeq = 1;
const blankTab = (key: number): RequestTab => ({
    key,
    serviceId: null,
    draft: null,
    savedSnapshot: '',
    lastRun: null,
    editorTab: 'params',
    notice: '',
});
const requestTabs = ref<RequestTab[]>([blankTab(1)]);
const activeTabKey = ref(1);
const runningTabKey = ref<number | null>(null);

const BASE_URL_TOKEN = '{' + '{baseUrl}' + '}';
const VAR_TOKEN = '{' + '{name}' + '}';
const METHODS: HttpMethod[] = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

const currentService = computed(
    () => services.value.find((s) => s.id === serviceId.value) ?? null,
);
const currentEnv = computed(
    () => environments.value.find((e) => e.id === environmentId.value) ?? null,
);
const dirty = computed(
    () => !!draft.value && JSON.stringify(draft.value) !== savedSnapshot.value,
);
const pathParamNames = computed(() =>
    [
        ...(draft.value?.operation_uri ?? '').matchAll(
            /(?<!\{)\{([A-Za-z0-9_-]+)\}(?!\})/g,
        ),
    ].map((m) => m[1]),
);

const tabItems = computed(() =>
    requestTabs.value.map((t) => {
        const active = t.key === activeTabKey.value;
        const d = active ? draft.value : t.draft;

        return {
            key: t.key,
            active,
            name: d?.name || 'New tab',
            method: d?.http_method ?? null,
            dirty: active
                ? dirty.value
                : !!t.draft && JSON.stringify(t.draft) !== t.savedSnapshot,
        };
    }),
);

function stashActiveTab() {
    const t = requestTabs.value.find((x) => x.key === activeTabKey.value);

    if (t) {
        Object.assign(t, {
            serviceId: serviceId.value,
            draft: draft.value,
            savedSnapshot: savedSnapshot.value,
            lastRun: lastRun.value,
            editorTab: editorTab.value,
            notice: notice.value,
        });
    }
}

function loadTab(t: RequestTab) {
    activeTabKey.value = t.key;
    serviceId.value = t.serviceId ?? serviceId.value;
    draft.value = t.draft;
    savedSnapshot.value = t.savedSnapshot;
    lastRun.value = t.lastRun;
    editorTab.value = t.editorTab;
    notice.value = t.notice;
    formErrors.value = {};
    editingService.value = null;
    view.value = 'tester';
}

function activateTab(key: number) {
    const t = requestTabs.value.find((x) => x.key === key);

    if (!t || key === activeTabKey.value) {
        return;
    }

    stashActiveTab();
    loadTab(t);
}

function openTab(init: Partial<Omit<RequestTab, 'key'>> = {}) {
    stashActiveTab();
    const t = { ...blankTab(++tabSeq), ...init };
    requestTabs.value.push(t);
    loadTab(t);
}

function closeTab(key: number) {
    const i = requestTabs.value.findIndex((x) => x.key === key);
    const item = tabItems.value[i];

    if (
        i < 0 ||
        (item.dirty && !confirm(`Close "${item.name}" without saving?`))
    ) {
        return;
    }

    const wasActive = key === activeTabKey.value;
    requestTabs.value.splice(i, 1);

    if (!requestTabs.value.length) {
        requestTabs.value.push(blankTab(++tabSeq));
    }

    if (wasActive) {
        loadTab(requestTabs.value[Math.max(0, i - 1)]);
    }
}

function openCaseInNewTab(c: IwsTestCase) {
    const d = toDraft(c);
    openTab({
        serviceId: c.iws_service_id,
        draft: d,
        savedSnapshot: JSON.stringify(d),
    });
}

// a link in a response opens as a new, unsaved request; GET links are sent
async function followLink(link: ResponseLink) {
    const result = linkToDraft(link, services.value);

    if ('error' in result) {
        notice.value = result.error;

        return;
    }

    expanded.value[result.serviceId] = true;
    openTab({
        serviceId: result.serviceId,
        draft: result.draft,
        savedSnapshot: JSON.stringify(result.draft),
    });

    if (link.method === 'GET') {
        await send();
    }
}

// ---- loading ----------------------------------------------------------
async function load() {
    loading.value = true;

    try {
        const data = await api.bootstrap();
        environments.value = data.environments;
        services.value = data.services;
        runs.value = data.runs;

        if (!serviceId.value && data.services[0]) {
            serviceId.value = data.services[0].id;
            expanded.value[data.services[0].id] = true;
            const first = data.services[0].test_cases[0];

            if (first) {
                selectCase(first);
            }
        }
    } catch (e) {
        loadError.value = e instanceof Error ? e.message : 'Failed to load';
    } finally {
        loading.value = false;
    }
}
onMounted(load);

// ---- selection --------------------------------------------------------
// Laravel turns blank strings into null; keep editor values as strings so the
// dirty check doesn't fire on a freshly loaded case
function cleanMap(
    map: Record<string, string | null> | null,
): Record<string, string> {
    return Object.fromEntries(
        Object.entries(map ?? {}).map(([k, v]) => [k, v ?? '']),
    );
}

function toDraft(c: IwsTestCase): TestCaseDraft {
    return JSON.parse(
        JSON.stringify({
            ...c,
            path_params: cleanMap(c.path_params),
            query_params: cleanMap(c.query_params),
            headers: cleanMap(c.headers),
            assertions: c.assertions ?? [],
        }),
    );
}

function confirmDiscard(): boolean {
    return !dirty.value || confirm('Discard unsaved changes to this request?');
}

function selectCase(c: IwsTestCase) {
    const openElsewhere = requestTabs.value.find(
        (t) => t.key !== activeTabKey.value && t.draft?.id === c.id,
    );

    if (openElsewhere) {
        activateTab(openElsewhere.key);

        return;
    }

    if (draft.value?.id === c.id || !confirmDiscard()) {
        return;
    }

    serviceId.value = c.iws_service_id;
    draft.value = toDraft(c);
    savedSnapshot.value = JSON.stringify(draft.value);
    lastRun.value = null;
    formErrors.value = {};
    notice.value = '';
    view.value = 'tester';
}

function newCase(service: IwsService) {
    // keep the current request in its tab
    if (draft.value) {
        openTab();
    }

    serviceId.value = service.id;
    expanded.value[service.id] = true;
    draft.value = {
        id: null,
        iws_service_id: service.id,
        name: `${String(service.test_cases.length + 1).padStart(2, '0')} New request`,
        operation_name: service.in_svc_name,
        http_method: 'GET',
        operation_uri: '',
        path_params: {},
        query_params: {},
        headers: {},
        content_type: null,
        body: null,
        assertions: [{ type: 'status', expected: '200' }],
        is_mutating: false,
        description: null,
    };
    savedSnapshot.value = '';
    lastRun.value = null;
    view.value = 'tester';
}

// keep path params in step with {placeholders} typed in the operation URI
watch(pathParamNames, (names) => {
    if (!draft.value) {
        return;
    }

    const current = draft.value.path_params ?? {};
    const next: Record<string, string> = {};

    for (const n of names) {
        next[n] = current[n] ?? '';
    }

    if (JSON.stringify(next) !== JSON.stringify(current)) {
        draft.value.path_params = next;
    }
});

// ---- preview (debounced) ---------------------------------------------
let previewTimer: ReturnType<typeof setTimeout> | undefined;
watch(
    [draft, environmentId],
    () => {
        clearTimeout(previewTimer);

        if (!draft.value || !serviceId.value) {
            return;
        }

        previewTimer = setTimeout(async () => {
            try {
                preview.value = await api.preview(
                    environmentId.value,
                    serviceId.value!,
                    draft.value!,
                );
            } catch {
                preview.value = null;
            }
        }, 300);
    },
    { deep: true },
);

// ---- actions ----------------------------------------------------------
function upsertCase(saved: IwsTestCase) {
    const svc = services.value.find((s) => s.id === saved.iws_service_id);

    if (!svc) {
        return;
    }

    const i = svc.test_cases.findIndex((c) => c.id === saved.id);

    if (i >= 0) {
        svc.test_cases[i] = saved;
    } else {
        svc.test_cases.push(saved);
    }

    svc.test_cases.sort(
        (a, b) => a.order - b.order || a.name.localeCompare(b.name),
    );
}

async function saveCase() {
    if (!draft.value) {
        return;
    }

    formErrors.value = {};

    try {
        const saved = await api.saveTestCase(draft.value);
        upsertCase(saved);
        draft.value = toDraft(saved);
        savedSnapshot.value = JSON.stringify(draft.value);
        notice.value = 'Saved.';
    } catch (e) {
        if (e instanceof ApiError) {
            formErrors.value = e.errors;
            notice.value = e.message;
        }
    }
}

async function duplicateCase() {
    if (!draft.value?.id) {
        return;
    }

    const copy = await api.duplicateTestCase(draft.value.id);
    upsertCase(copy);
    selectCase(copy);
}

async function deleteCase() {
    if (!draft.value?.id || !confirm(`Delete "${draft.value.name}"?`)) {
        return;
    }

    const { id, iws_service_id } = draft.value;
    await api.deleteTestCase(id);
    const svc = services.value.find((s) => s.id === iws_service_id);

    if (svc) {
        svc.test_cases = svc.test_cases.filter((c) => c.id !== id);
    }

    draft.value = null;
    savedSnapshot.value = '';
}

async function send(confirmProductionWrite = false) {
    if (!draft.value || !serviceId.value || !environmentId.value) {
        return;
    }

    running.value = true;
    notice.value = '';
    const tabKey = activeTabKey.value;
    runningTabKey.value = tabKey;

    try {
        const run = await api.run(
            environmentId.value,
            serviceId.value,
            draft.value,
            confirmProductionWrite,
        );

        // the user may have switched tabs while this was running
        if (activeTabKey.value === tabKey) {
            lastRun.value = run;
        } else {
            const t = requestTabs.value.find((x) => x.key === tabKey);

            if (t) {
                t.lastRun = run;
            }
        }

        runs.value = [run, ...runs.value].slice(0, 50);
    } catch (e) {
        // production write guard: ask, then resend with the confirmation flag
        if (e instanceof ApiError && e.requiresConfirmation) {
            running.value = false;

            if (confirm(e.message)) {
                await send(true);
            }

            return;
        }

        notice.value = e instanceof ApiError ? e.message : 'Run failed';

        if (e instanceof ApiError) {
            formErrors.value = e.errors;
        }
    } finally {
        running.value = false;
        runningTabKey.value = null;
    }
}

async function runSuite(service: IwsService) {
    if (!environmentId.value) {
        return;
    }

    suiteRunning.value = true;

    try {
        const result = await api.runService(service.id, environmentId.value);
        suite.value = {
            service: service.in_svc_name,
            env: currentEnv.value?.name ?? '',
            ...result,
        };
        runs.value = [...result.runs, ...runs.value].slice(0, 50);
    } finally {
        suiteRunning.value = false;
    }
}

const importInput = ref<HTMLInputElement | null>(null);
const importing = ref(false);

async function importSpec(event: Event) {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';

    if (!file) {
        return;
    }

    importing.value = true;

    try {
        // some phones save text files with a byte-order mark, which breaks JSON parsing
        const text = (await file.text()).replace(/^\uFEFF/, '');
        const result = await api.importOpenApi(text);
        (result.services ?? [result.service]).forEach((s) => onServiceSaved(s));
        environments.value = result.environments;
        notice.value = '';
        alert(
            `${(result.services ?? [result.service]).map((s) => s.in_svc_name).join(', ')}: ${result.added.length} test case(s) added` +
                (result.added.length ? '' : ' (all already existed)') +
                (result.base_url
                    ? `.\n\nThe spec's server base URL is ${result.base_url}. Make sure an environment points there.`
                    : '.'),
        );
    } catch (e) {
        alert(e instanceof ApiError ? e.message : 'Import failed');
    } finally {
        importing.value = false;
    }
}

async function openRun(summary: IwsRunSummary) {
    const run = await api.showRun(summary.id);
    const svc = services.value.find((s) =>
        s.test_cases.some((c) => c.id === run.iws_test_case_id),
    );
    const c = svc?.test_cases.find((x) => x.id === run.iws_test_case_id);

    if (c && draft.value?.id !== c.id) {
        selectCase(c);
    }

    view.value = 'tester';
    lastRun.value = run;
}

function onServiceSaved(saved: IwsService) {
    const i = services.value.findIndex((s) => s.id === saved.id);

    if (i >= 0) {
        services.value[i] = saved;
    } else {
        services.value.push(saved);
    }

    serviceId.value = saved.id;
    expanded.value[saved.id] = true;
    editingService.value = null;
}

function onServiceDeleted(id: number) {
    services.value = services.value.filter((s) => s.id !== id);

    if (draft.value?.iws_service_id === id) {
        draft.value = null;
    }

    editingService.value = null;
}

// ---- environment variables ------------------------------------------
// Connection settings live in Settings > Environments; here we only edit the
// {{variables}} of the environment currently in use.
const varsDraft = ref<KeyValue | null>(null);
const varsSaving = ref(false);
const varsMessage = ref('');
const varsDirty = computed(
    () =>
        JSON.stringify(varsDraft.value ?? {}) !==
        JSON.stringify(currentEnv.value?.variables ?? {}),
);

// reset the editor when the environment in use changes (or first loads)
watch(
    () => currentEnv.value?.id,
    () => {
        varsDraft.value = { ...(currentEnv.value?.variables ?? {}) };
        varsMessage.value = '';
    },
    { immediate: true },
);

// Fill the editor from a Postman environment file ({ values: [{ key, value }] })
// or a plain { name: value } JSON object. Connection keys stay in Settings, and
// a blank value in the file never clears a value already set. Nothing is saved
// until Save variables.
const varsFileInput = ref<HTMLInputElement | null>(null);
const RESERVED_VARS = ['baseUrl', 'username', 'password', 'isProduction'];

async function loadVariablesFile(event: Event) {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';

    if (!file) {
        return;
    }

    let doc: unknown;

    try {
        doc = JSON.parse((await file.text()).replace(/^\uFEFF/, ''));
    } catch {
        varsMessage.value = 'The file is not valid JSON.';

        return;
    }

    const pairs: [string, string][] = [];

    if (
        doc &&
        typeof doc === 'object' &&
        Array.isArray((doc as { values?: unknown }).values)
    ) {
        for (const v of (
            doc as {
                values: { key?: unknown; value?: unknown; enabled?: unknown }[];
            }
        ).values) {
            if (v && typeof v.key === 'string' && v.enabled !== false) {
                pairs.push([v.key, v.value == null ? '' : String(v.value)]);
            }
        }
    } else if (doc && typeof doc === 'object' && !Array.isArray(doc)) {
        for (const [k, v] of Object.entries(doc as Record<string, unknown>)) {
            if (v == null || typeof v !== 'object') {
                pairs.push([k, v == null ? '' : String(v)]);
            }
        }
    } else {
        varsMessage.value =
            'Expected a Postman environment or a { name: value } object.';

        return;
    }

    const next: KeyValue = { ...(varsDraft.value ?? {}) };
    let set = 0;
    let added = 0;

    for (const [key, value] of pairs) {
        if (RESERVED_VARS.includes(key) || key.trim() === '') {
            continue;
        }

        if (!(key in next)) {
            next[key] = value;
            added++;
        } else if (value !== '' && next[key] !== value) {
            next[key] = value;
            set++;
        }
    }

    varsDraft.value = next;
    varsMessage.value = `${set} value(s) changed, ${added} variable(s) added from ${file.name}. Review, then Save variables.`;
}

async function saveVariables() {
    if (!currentEnv.value) {
        return;
    }

    varsSaving.value = true;
    varsMessage.value = '';

    try {
        const saved = await api.saveVariables(
            currentEnv.value.id,
            varsDraft.value,
        );
        const i = environments.value.findIndex((e) => e.id === saved.id);

        if (i >= 0) {
            environments.value[i] = saved;
        }

        varsMessage.value = 'Saved.';
    } catch (e) {
        varsMessage.value = e instanceof ApiError ? e.message : 'Save failed';
    } finally {
        varsSaving.value = false;
    }
}

// an environment added in Settings (or another tab) isn't in our list yet
watch(environmentId, async (id) => {
    if (id && !loading.value && !currentEnv.value) {
        environments.value = (await api.bootstrap()).environments;
    }
});

function formatBody() {
    if (!draft.value?.body) {
        return;
    }

    try {
        draft.value.body = JSON.stringify(
            JSON.parse(draft.value.body),
            null,
            2,
        );
    } catch {
        notice.value = 'Body is not valid JSON (XML bodies are left as-is).';
    }
}

function onKeydown(e: KeyboardEvent) {
    if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
        e.preventDefault();
        send();
    }

    if (
        (e.ctrlKey || e.metaKey) &&
        e.key.toLowerCase() === 's' &&
        view.value === 'tester'
    ) {
        e.preventDefault();
        saveCase();
    }
}

const methodColor: Record<HttpMethod, string> = {
    GET: 'text-emerald-600',
    POST: 'text-amber-600',
    PUT: 'text-blue-600',
    PATCH: 'text-violet-600',
    DELETE: 'text-red-600',
};

const tabCounts = computed(() => ({
    params:
        Object.keys(draft.value?.query_params ?? {}).length +
        pathParamNames.value.length,
    headers: Object.keys(draft.value?.headers ?? {}).length,
    body: draft.value?.body ? 1 : 0,
    assertions: draft.value?.assertions?.length ?? 0,
    notes: draft.value?.description ? 1 : 0,
}));

const textareaClass =
    'w-full rounded-md border border-input bg-transparent px-3 py-2 font-mono text-xs shadow-xs outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30';
</script>

<template>
    <Head title="Carmel IWS API Tester" />

    <div class="flex h-full flex-1 flex-col gap-4 p-4" @keydown="onKeydown">
        <!-- Header -->
        <div class="flex flex-wrap items-center gap-3">
            <div class="flex items-center gap-3">
                <div class="rounded-lg bg-blue-100 p-2 dark:bg-blue-900/30">
                    <Webhook class="size-6 text-blue-600 dark:text-blue-400" />
                </div>
                <div>
                    <h1 class="text-xl font-semibold">Carmel IWS API Tester</h1>
                    <p class="text-xs text-muted-foreground">
                        Oracle CCS Inbound Web Services · runs from the server ·
                        Postman export
                    </p>
                </div>
            </div>

            <div class="ml-auto flex flex-wrap items-center gap-2">
                <span class="text-xs text-muted-foreground"
                    >Running against</span
                >
                <span
                    v-if="currentEnv"
                    class="rounded-md border px-2 py-1 text-sm font-medium"
                    :title="currentEnv.base_url"
                    >{{ currentEnv.name }}</span
                >
                <Link
                    v-else
                    href="/settings/environments"
                    class="text-sm text-destructive underline"
                    >Set up an environment</Link
                >
                <Badge v-if="currentEnv?.is_production" variant="destructive"
                    >PRODUCTION</Badge
                >
                <Button
                    as="a"
                    variant="outline"
                    size="sm"
                    :href="api.collectionUrl()"
                >
                    <Download /> Postman collection
                </Button>
                <Button
                    v-if="currentEnv"
                    as="a"
                    variant="outline"
                    size="sm"
                    :href="api.environmentUrl(currentEnv.id)"
                >
                    <Download /> Postman env
                </Button>
            </div>
        </div>

        <!-- View tabs -->
        <div class="flex gap-1 border-b">
            <button
                v-for="t in [
                    { id: 'tester', label: 'Tester' },
                    {
                        id: 'variables',
                        label: `Variables (${Object.keys(currentEnv?.variables ?? {}).length})`,
                    },
                    { id: 'history', label: 'Run history' },
                ] as const"
                :key="t.id"
                type="button"
                class="border-b-2 px-4 py-2 text-sm font-medium"
                :class="
                    view === t.id
                        ? 'border-primary'
                        : 'border-transparent text-muted-foreground'
                "
                @click="view = t.id"
            >
                {{ t.label }}
            </button>
        </div>

        <div v-if="loading" class="text-sm text-muted-foreground">Loading…</div>
        <div v-else-if="loadError" class="text-sm text-destructive">
            {{ loadError }}
        </div>

        <!-- VARIABLES (of the environment in use) -->
        <div v-else-if="view === 'variables'" class="max-w-3xl space-y-4">
            <div v-if="!currentEnv" class="text-sm text-muted-foreground">
                No environment is in use.
                <Link href="/settings/environments" class="underline"
                    >Set one up in Settings</Link
                >.
            </div>
            <template v-else>
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <h2 class="font-medium">
                            Variables for {{ currentEnv.name }}
                            <Badge
                                v-if="currentEnv.is_production"
                                variant="destructive"
                                >PROD</Badge
                            >
                        </h2>
                        <p class="text-xs text-muted-foreground">
                            Used in requests as {{ VAR_TOKEN }}.
                            {{ BASE_URL_TOKEN }} comes from the environment's
                            base URL. Switch environments in the header to edit
                            another environment's values.
                        </p>
                    </div>
                    <Button as-child variant="ghost" size="sm">
                        <Link href="/settings/environments"
                            ><Settings2 /> Connection settings</Link
                        >
                    </Button>
                </div>
                <KeyValueEditor
                    v-model="varsDraft"
                    key-placeholder="personId"
                    value-placeholder="1234567890"
                />
                <div class="flex items-center gap-2">
                    <Button
                        :disabled="varsSaving || !varsDirty"
                        @click="saveVariables"
                        ><Save /> Save variables</Button
                    >
                    <Button
                        variant="outline"
                        title="Fill the variables from a Postman environment file (baseUrl, username and password are skipped)"
                        @click="varsFileInput?.click()"
                        ><Upload /> Load from file</Button
                    >
                    <input
                        ref="varsFileInput"
                        type="file"
                        class="hidden"
                        aria-label="Postman environment file"
                        @change="loadVariablesFile"
                    />
                    <span class="text-sm text-muted-foreground">{{
                        varsMessage
                    }}</span>
                </div>
            </template>
        </div>

        <!-- HISTORY -->
        <div
            v-else-if="view === 'history'"
            class="overflow-auto rounded-lg border"
        >
            <table class="w-full text-sm">
                <thead
                    class="bg-muted/50 text-left text-xs text-muted-foreground"
                >
                    <tr>
                        <th class="px-3 py-2">When</th>
                        <th class="px-3 py-2">Result</th>
                        <th class="px-3 py-2">Test case</th>
                        <th class="px-3 py-2">Env</th>
                        <th class="px-3 py-2">Status</th>
                        <th class="px-3 py-2">Time</th>
                        <th class="px-3 py-2">URL</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!runs.length">
                        <td
                            colspan="7"
                            class="px-3 py-6 text-center text-muted-foreground"
                        >
                            No runs yet.
                        </td>
                    </tr>
                    <tr
                        v-for="r in runs"
                        :key="r.id"
                        class="cursor-pointer border-t hover:bg-accent"
                        @click="openRun(r)"
                    >
                        <td class="px-3 py-2 whitespace-nowrap">
                            {{ new Date(r.created_at).toLocaleString() }}
                        </td>
                        <td class="px-3 py-2">
                            <CheckCircle2
                                v-if="r.passed"
                                class="size-4 text-emerald-600"
                            />
                            <XCircle v-else class="size-4 text-red-600" />
                        </td>
                        <td class="px-3 py-2">
                            {{ r.test_case?.name ?? '(ad hoc)' }}
                        </td>
                        <td class="px-3 py-2">
                            {{ r.environment?.name ?? '' }}
                        </td>
                        <td class="px-3 py-2">{{ r.status_code ?? '—' }}</td>
                        <td class="px-3 py-2">{{ r.duration_ms }} ms</td>
                        <td
                            class="max-w-md truncate px-3 py-2 font-mono text-xs"
                            :title="r.url"
                        >
                            {{ r.http_method }} {{ r.url }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- TESTER -->
        <div v-else class="grid min-h-0 flex-1 gap-4 lg:grid-cols-[280px_1fr]">
            <!-- Service / test case tree -->
            <aside class="space-y-3">
                <div class="flex items-center justify-between">
                    <h2
                        class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                    >
                        Services
                    </h2>
                    <div class="flex">
                        <Button
                            variant="ghost"
                            size="sm"
                            title="Import a REST IWS OpenAPI spec (CCS View Specification JSON) or a Postman v2.1 collection"
                            :disabled="importing"
                            @click="importInput?.click()"
                            ><Upload /> Import</Button
                        >
                        <Button
                            variant="ghost"
                            size="sm"
                            @click="editingService = 'new'"
                            ><Plus /> IWS</Button
                        >
                    </div>
                    <!-- no accept filter: Android pickers filter by MIME type and
                         grey out .json files saved as text/plain or octet-stream;
                         the server rejects anything that isn't valid JSON -->
                    <input
                        ref="importInput"
                        type="file"
                        class="hidden"
                        aria-label="OpenAPI or Postman collection file"
                        @change="importSpec"
                    />
                </div>

                <div
                    v-for="svc in services"
                    :key="svc.id"
                    class="rounded-lg border"
                >
                    <div class="flex items-center gap-1 px-2 py-2">
                        <button
                            type="button"
                            class="flex flex-1 items-center gap-1 text-left text-sm font-medium"
                            @click="expanded[svc.id] = !expanded[svc.id]"
                        >
                            <ChevronDown
                                v-if="expanded[svc.id]"
                                class="size-4"
                            />
                            <ChevronRight v-else class="size-4" />
                            <span class="truncate font-mono">{{
                                svc.in_svc_name
                            }}</span>
                        </button>
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            title="Edit service"
                            @click="editingService = svc"
                        >
                            <Pencil />
                        </Button>
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            title="Run all test cases"
                            :disabled="suiteRunning || !environmentId"
                            @click="runSuite(svc)"
                        >
                            <PlayCircle />
                        </Button>
                    </div>
                    <div v-if="expanded[svc.id]" class="border-t py-1">
                        <button
                            v-for="c in svc.test_cases"
                            :key="c.id"
                            type="button"
                            class="flex w-full items-center gap-2 px-3 py-1.5 text-left text-xs hover:bg-accent"
                            :class="{
                                'bg-accent font-medium': draft?.id === c.id,
                            }"
                            title="Ctrl/⌘-click or middle-click: open in a new tab"
                            @click.exact="selectCase(c)"
                            @click.ctrl.exact="openCaseInNewTab(c)"
                            @click.meta.exact="openCaseInNewTab(c)"
                            @auxclick.middle.prevent="openCaseInNewTab(c)"
                        >
                            <span
                                class="w-12 shrink-0 font-mono font-semibold"
                                :class="methodColor[c.http_method]"
                            >
                                {{ c.http_method }}
                            </span>
                            <span class="truncate">{{ c.name }}</span>
                            <PenLine
                                v-if="c.is_mutating"
                                class="ml-auto size-3.5 shrink-0 text-amber-600"
                                aria-label="Writes data"
                            />
                        </button>
                        <button
                            type="button"
                            class="flex w-full items-center gap-2 px-3 py-1.5 text-left text-xs text-muted-foreground hover:bg-accent"
                            @click="newCase(svc)"
                        >
                            <FilePlus2 class="size-3.5" /> New request
                        </button>
                    </div>
                </div>

                <!-- Suite result -->
                <div
                    v-if="suiteRunning"
                    class="rounded-lg border p-3 text-xs text-muted-foreground"
                >
                    Running all test cases…
                </div>
                <div v-else-if="suite" class="space-y-2 rounded-lg border p-3">
                    <div class="flex items-center justify-between text-xs">
                        <span class="font-medium"
                            >{{ suite.service }} on {{ suite.env }}</span
                        >
                        <Badge
                            :class="
                                suite.passed === suite.total
                                    ? 'bg-emerald-600 text-white'
                                    : ''
                            "
                            :variant="
                                suite.passed === suite.total
                                    ? 'default'
                                    : 'destructive'
                            "
                        >
                            {{ suite.passed }}/{{ suite.total }} passed
                        </Badge>
                    </div>
                    <p
                        v-if="suite.skipped.length"
                        class="text-xs text-amber-700 dark:text-amber-400"
                    >
                        Skipped on production (writes data):
                        {{ suite.skipped.join(', ') }}
                    </p>
                    <button
                        v-for="r in suite.runs"
                        :key="r.id"
                        type="button"
                        class="flex w-full items-center gap-2 text-left text-xs hover:underline"
                        @click="openRun(r)"
                    >
                        <CheckCircle2
                            v-if="r.passed"
                            class="size-3.5 shrink-0 text-emerald-600"
                        />
                        <XCircle
                            v-else
                            class="size-3.5 shrink-0 text-red-600"
                        />
                        <span class="truncate">{{ r.test_case?.name }}</span>
                        <span class="ml-auto text-muted-foreground">{{
                            r.status_code ?? '—'
                        }}</span>
                    </button>
                </div>
            </aside>

            <!-- Main panel -->
            <section class="flex min-w-0 flex-col gap-4">
                <div
                    class="flex items-end gap-1 overflow-x-auto border-b"
                    role="tablist"
                    aria-label="Open requests"
                >
                    <div
                        v-for="t in tabItems"
                        :key="t.key"
                        class="flex max-w-60 shrink-0 items-center rounded-t-md border border-b-0 text-xs"
                        :class="
                            t.active
                                ? 'bg-card font-medium'
                                : 'bg-muted/40 text-muted-foreground hover:bg-accent'
                        "
                    >
                        <button
                            type="button"
                            role="tab"
                            :aria-selected="t.active"
                            class="flex min-w-0 items-center gap-1.5 py-1.5 pr-1 pl-3"
                            @click="activateTab(t.key)"
                            @auxclick.middle.prevent="closeTab(t.key)"
                        >
                            <span
                                v-if="t.method"
                                class="font-mono text-[10px] font-semibold"
                                :class="methodColor[t.method]"
                                >{{ t.method }}</span
                            >
                            <span class="truncate">{{ t.name }}</span>
                            <span
                                v-if="t.dirty"
                                class="size-1.5 shrink-0 rounded-full bg-amber-500"
                                aria-label="unsaved"
                            />
                        </button>
                        <button
                            type="button"
                            class="mr-1 rounded p-0.5 hover:bg-muted"
                            :aria-label="`Close ${t.name}`"
                            @click="closeTab(t.key)"
                        >
                            <X class="size-3" />
                        </button>
                    </div>
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        class="mb-0.5"
                        title="New request tab"
                        :disabled="!currentService"
                        @click="currentService && newCase(currentService)"
                    >
                        <Plus />
                    </Button>
                </div>

                <div v-if="editingService" class="rounded-lg border p-4">
                    <h2 class="mb-3 text-sm font-semibold">
                        {{
                            editingService === 'new'
                                ? 'New inbound web service'
                                : editingService.in_svc_name
                        }}
                    </h2>
                    <ServiceForm
                        :service="
                            editingService === 'new' ? null : editingService
                        "
                        @saved="onServiceSaved"
                        @deleted="onServiceDeleted"
                        @cancel="editingService = null"
                    />
                </div>

                <div
                    v-else-if="!draft"
                    class="rounded-lg border p-8 text-center text-sm text-muted-foreground"
                >
                    Pick a test case on the left, or add a new request.
                </div>

                <template v-else>
                    <!-- Request line -->
                    <div class="space-y-2 rounded-lg border p-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <Input
                                v-model="draft.name"
                                class="h-8 max-w-sm font-medium"
                                aria-label="Test case name"
                            />
                            <label
                                class="flex items-center gap-1.5 text-xs"
                                title="Requests that change data need confirmation on production environments"
                            >
                                <input
                                    v-model="draft.is_mutating"
                                    type="checkbox"
                                />
                                Writes data
                            </label>
                            <span v-if="dirty" class="text-xs text-amber-600"
                                >unsaved</span
                            >
                            <span class="text-xs text-muted-foreground">{{
                                notice
                            }}</span>
                            <div class="ml-auto flex gap-1">
                                <Button
                                    size="sm"
                                    variant="outline"
                                    @click="saveCase"
                                    ><Save /> Save</Button
                                >
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    :disabled="!draft.id"
                                    title="Duplicate"
                                    @click="duplicateCase"
                                >
                                    <Copy />
                                </Button>
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    :disabled="!draft.id"
                                    title="Delete"
                                    @click="deleteCase"
                                >
                                    <Trash2 />
                                </Button>
                            </div>
                        </div>
                        <p
                            v-if="formErrors.name"
                            class="text-xs text-destructive"
                        >
                            {{ formErrors.name[0] }}
                        </p>

                        <div class="flex items-center gap-2">
                            <select
                                v-model="draft.http_method"
                                class="h-9 rounded-md border border-input bg-transparent px-2 font-mono text-sm font-semibold shadow-xs dark:bg-input/30"
                                :class="methodColor[draft.http_method]"
                                aria-label="HTTP method"
                            >
                                <option
                                    v-for="m in METHODS"
                                    :key="m"
                                    :value="m"
                                >
                                    {{ m }}
                                </option>
                            </select>
                            <div
                                class="flex h-9 flex-1 items-center overflow-hidden rounded-md border border-input font-mono text-xs dark:bg-input/30"
                            >
                                <span
                                    class="truncate px-2 text-muted-foreground"
                                    :title="currentService?.computed_path"
                                >
                                    {{ BASE_URL_TOKEN
                                    }}{{ currentService?.computed_path }}
                                </span>
                                <input
                                    v-model="draft.operation_uri"
                                    class="h-full min-w-24 flex-1 bg-transparent px-1 outline-none"
                                    placeholder="/operation-uri/{pathParam}"
                                    aria-label="Operation URI component"
                                />
                            </div>
                            <Button
                                :disabled="running || !environmentId"
                                @click="send()"
                            >
                                <Play /> {{ running ? 'Sending…' : 'Send' }}
                            </Button>
                        </div>

                        <div
                            class="font-mono text-xs break-all text-muted-foreground"
                        >
                            <template v-if="preview">
                                → {{ preview.url }}
                                <span
                                    v-if="preview.unresolved.length"
                                    class="text-amber-600"
                                >
                                    (unset: {{ preview.unresolved.join(', ') }})
                                </span>
                            </template>
                        </div>
                        <p class="text-[11px] text-muted-foreground">
                            Ctrl/⌘+Enter sends · Ctrl/⌘+S saves
                        </p>
                    </div>

                    <!-- Editor tabs -->
                    <div class="rounded-lg border">
                        <div class="flex gap-1 border-b px-2">
                            <button
                                v-for="t in [
                                    'params',
                                    'headers',
                                    'body',
                                    'assertions',
                                    'notes',
                                ] as const"
                                :key="t"
                                type="button"
                                class="border-b-2 px-3 py-2 text-xs font-medium capitalize"
                                :class="
                                    editorTab === t
                                        ? 'border-primary'
                                        : 'border-transparent text-muted-foreground'
                                "
                                @click="editorTab = t"
                            >
                                {{ t }}
                                <span
                                    v-if="tabCounts[t]"
                                    class="ml-1 rounded-full bg-muted px-1.5"
                                    >{{ tabCounts[t] }}</span
                                >
                            </button>
                        </div>

                        <div class="p-4">
                            <div
                                v-if="editorTab === 'params'"
                                class="space-y-4"
                            >
                                <div
                                    v-if="pathParamNames.length"
                                    class="space-y-2"
                                >
                                    <h3 class="text-xs font-semibold">
                                        Path parameters
                                    </h3>
                                    <div
                                        v-for="name in pathParamNames"
                                        :key="name"
                                        class="flex items-center gap-2"
                                    >
                                        <span class="w-2/5 font-mono text-xs">{{
                                            '{' + name + '}'
                                        }}</span>
                                        <Input
                                            v-model="draft.path_params![name]"
                                            class="h-8 flex-1 font-mono text-xs"
                                            placeholder="value or {{variable}}"
                                        />
                                    </div>
                                </div>
                                <div class="space-y-2">
                                    <h3 class="text-xs font-semibold">
                                        Query parameters
                                    </h3>
                                    <KeyValueEditor
                                        v-model="draft.query_params"
                                        key-placeholder="personId"
                                    />
                                </div>
                                <div class="space-y-1">
                                    <h3 class="text-xs font-semibold">
                                        IWS operation
                                    </h3>
                                    <Input
                                        :model-value="
                                            draft.operation_name ?? ''
                                        "
                                        @update:model-value="
                                            draft.operation_name =
                                                String($event) || null
                                        "
                                        class="h-8 max-w-sm font-mono text-xs"
                                        placeholder="OPERATION_NAME"
                                    />
                                </div>
                            </div>

                            <KeyValueEditor
                                v-else-if="editorTab === 'headers'"
                                v-model="draft.headers"
                                key-placeholder="Header"
                            />

                            <div
                                v-else-if="editorTab === 'body'"
                                class="space-y-2"
                            >
                                <div class="flex items-center gap-2">
                                    <select
                                        v-model="draft.content_type"
                                        class="h-8 rounded-md border border-input bg-transparent px-2 text-xs dark:bg-input/30"
                                        aria-label="Content type"
                                    >
                                        <option :value="null">
                                            Auto-detect
                                        </option>
                                        <option value="application/json">
                                            application/json
                                        </option>
                                        <option value="application/xml">
                                            application/xml
                                        </option>
                                        <option value="text/xml; charset=utf-8">
                                            text/xml (SOAP 1.1)
                                        </option>
                                    </select>
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        @click="formatBody"
                                        >Format JSON</Button
                                    >
                                </div>
                                <textarea
                                    v-model="draft.body"
                                    rows="12"
                                    :class="textareaClass"
                                    placeholder='{ "personId": "{{personId}}" }'
                                    spellcheck="false"
                                />
                            </div>

                            <AssertionEditor
                                v-else-if="editorTab === 'assertions'"
                                v-model="draft.assertions"
                            />

                            <textarea
                                v-else
                                v-model="draft.description"
                                rows="6"
                                :class="textareaClass"
                                placeholder="What this test proves, test data needed, linked ticket…"
                            />
                        </div>
                    </div>

                    <ResponseViewer
                        :run="lastRun"
                        :running="running && runningTabKey === activeTabKey"
                        class="min-h-64"
                        @follow="followLink"
                    />
                </template>
            </section>
        </div>
    </div>
</template>
