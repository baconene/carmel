<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    ChartBar,
    CheckCircle2,
    Copy,
    Download,
    ChartGantt,
    Table2,
    XCircle,
} from '@lucide/vue';
import { computed, reactive, ref } from 'vue';
import Breakdown from '@/components/iws/visualize/Breakdown.vue';
import DataTable from '@/components/iws/visualize/DataTable.vue';
import JsonTree from '@/components/iws/visualize/JsonTree.vue';
import Timeline from '@/components/iws/visualize/Timeline.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    badgeClass,
    displayValue,
    findCollections,
    findLookups,
    formatDate,
    isLookup,
    parseBody,
    summaryFields,
} from '@/lib/responseAnalysis';
import type { IwsRun } from '@/types/iws';

type VisualRun = IwsRun & {
    test_case?: {
        id: number;
        name: string;
        service?: { id: number; in_svc_name: string } | null;
    } | null;
    environment?: { id: number; name: string; is_production: boolean } | null;
};

const props = defineProps<{ run: VisualRun }>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Carmel IWS API Tester', href: '/tools/iws-tester' },
            { title: 'Visualize response', href: '' },
        ],
    },
});

const contentType = computed(
    () => props.run.response_headers?.['content-type'] ?? '',
);
const data = computed(() =>
    parseBody(props.run.response_body, contentType.value),
);
const collections = computed(() => findCollections(data.value));
const lookups = computed(() => findLookups(collections.value));
const summary = computed(() => summaryFields(data.value));

// lookup lists (code + description) are shown as the meaning of codes, not as data
const dataCollections = computed(() => {
    const main = collections.value.filter((c) => !isLookup(c));

    return main.length ? main : collections.value;
});

type View = 'timeline' | 'table' | 'breakdown';
const views = reactive<Record<string, View>>({});

function viewFor(path: string): View {
    const c = dataCollections.value.find((x) => x.path === path);

    return views[path] ?? (c?.dateColumn ? 'timeline' : 'table');
}

const title = computed(
    () =>
        props.run.test_case?.name ??
        `${props.run.http_method} ${props.run.url.split('?')[0].split('/').slice(-2).join('/')}`,
);

const statusClass = computed(() => {
    const s = props.run.status_code;

    if (!s) {
        return 'bg-slate-500';
    }

    return s < 300 ? 'bg-emerald-600' : s < 500 ? 'bg-amber-600' : 'bg-red-600';
});

const copied = ref(false);
async function copyJson() {
    await navigator.clipboard.writeText(
        data.value
            ? JSON.stringify(data.value, null, 2)
            : (props.run.response_body ?? ''),
    );
    copied.value = true;
    setTimeout(() => (copied.value = false), 1500);
}

function download() {
    const isJson = data.value !== null;
    const blob = new Blob(
        [
            isJson
                ? JSON.stringify(data.value, null, 2)
                : (props.run.response_body ?? ''),
        ],
        { type: isJson ? 'application/json' : 'text/plain' },
    );
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `iws-run-${props.run.id}.${isJson ? 'json' : 'txt'}`;
    a.click();
    URL.revokeObjectURL(a.href);
}

function label(path: string): string {
    return path.split('.').pop() ?? path;
}
</script>

<template>
    <Head :title="`Visualize · ${title}`" />

    <div class="mx-auto w-full max-w-6xl space-y-6 p-4 md:p-6">
        <!-- what was called -->
        <header class="space-y-2">
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-lg font-semibold">{{ title }}</h1>
                <span
                    v-if="run.test_case?.service"
                    class="text-sm text-muted-foreground"
                    >{{ run.test_case.service.in_svc_name }}</span
                >
            </div>
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <Badge :class="[statusClass, 'border-transparent text-white']">
                    {{ run.status_code ?? 'No response' }}
                </Badge>
                <Badge
                    v-if="run.passed"
                    class="border-transparent bg-emerald-600 text-white"
                    ><CheckCircle2 /> Passed</Badge
                >
                <Badge v-else variant="destructive"><XCircle /> Failed</Badge>
                <span class="text-muted-foreground"
                    >{{ run.duration_ms }} ms</span
                >
                <span v-if="run.environment" class="text-muted-foreground">
                    · {{ run.environment.name }}
                    <Badge
                        v-if="run.environment.is_production"
                        variant="destructive"
                        >PROD</Badge
                    >
                </span>
                <span class="text-muted-foreground"
                    >· {{ formatDate(run.created_at) }}</span
                >
                <div class="ml-auto flex gap-1">
                    <Button variant="outline" size="sm" @click="copyJson"
                        ><Copy /> {{ copied ? 'Copied' : 'Copy' }}</Button
                    >
                    <Button variant="outline" size="sm" @click="download"
                        ><Download /> Download</Button
                    >
                </div>
            </div>
            <p
                class="truncate font-mono text-[11px] text-muted-foreground"
                :title="run.url"
            >
                {{ run.http_method }} {{ run.url }}
            </p>
            <p
                v-if="run.error"
                class="rounded-md bg-red-50 px-3 py-2 text-xs text-red-800 dark:bg-red-950/40 dark:text-red-200"
            >
                {{ run.error }}
            </p>
        </header>

        <div
            v-if="data === null"
            class="rounded-lg border p-6 text-sm text-muted-foreground"
        >
            <template v-if="!run.response_body"
                >The response was empty.</template
            >
            <template v-else>
                This response isn't JSON or XML, so there's nothing to chart.
                <pre
                    class="mt-3 font-mono text-xs break-all whitespace-pre-wrap"
                    >{{ run.response_body }}</pre>
            </template>
        </div>

        <template v-else>
            <!-- single values (accountId, totals, flags) -->
            <section
                v-if="summary.length"
                class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-4"
            >
                <div
                    v-for="f in summary"
                    :key="f.path"
                    class="rounded-lg border bg-card px-3 py-2"
                >
                    <div
                        class="truncate text-[11px] text-muted-foreground"
                        :title="f.path"
                    >
                        {{ f.path }}
                    </div>
                    <div
                        class="truncate text-sm font-medium"
                        :title="String(f.value)"
                    >
                        {{ displayValue(f.value, lookups) || '—' }}
                    </div>
                </div>
            </section>

            <!-- every list in the response -->
            <section
                v-for="c in dataCollections"
                :key="c.path"
                class="space-y-3 rounded-lg border bg-card p-4"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <h2 class="font-medium" :title="c.path">
                        {{ label(c.path) }}
                    </h2>
                    <span class="text-xs text-muted-foreground"
                        >{{ c.rows.length }} row{{
                            c.rows.length === 1 ? '' : 's'
                        }}</span
                    >
                    <span
                        v-if="c.path.includes('.')"
                        class="font-mono text-[11px] text-muted-foreground"
                        >{{ c.path }}</span
                    >
                    <div class="ml-auto flex rounded-md border p-0.5">
                        <Button
                            v-if="c.dateColumn"
                            size="sm"
                            :variant="
                                viewFor(c.path) === 'timeline'
                                    ? 'secondary'
                                    : 'ghost'
                            "
                            class="h-7"
                            @click="views[c.path] = 'timeline'"
                            ><ChartGantt /> Timeline</Button
                        >
                        <Button
                            size="sm"
                            :variant="
                                viewFor(c.path) === 'table'
                                    ? 'secondary'
                                    : 'ghost'
                            "
                            class="h-7"
                            @click="views[c.path] = 'table'"
                            ><Table2 /> Table</Button
                        >
                        <Button
                            v-if="c.categoryColumns.length"
                            size="sm"
                            :variant="
                                viewFor(c.path) === 'breakdown'
                                    ? 'secondary'
                                    : 'ghost'
                            "
                            class="h-7"
                            @click="views[c.path] = 'breakdown'"
                            ><ChartBar /> Breakdown</Button
                        >
                    </div>
                </div>

                <Timeline
                    v-if="viewFor(c.path) === 'timeline'"
                    :collection="c"
                    :lookups="lookups"
                />
                <Breakdown
                    v-else-if="viewFor(c.path) === 'breakdown'"
                    :collection="c"
                    :lookups="lookups"
                />
                <DataTable v-else :collection="c" :lookups="lookups" />
            </section>

            <!-- code meanings found in the response (e.g. interactionTypes) -->
            <section
                v-if="lookups.size"
                class="space-y-2 rounded-lg border bg-card p-4"
            >
                <h2 class="text-sm font-medium">Codes in this response</h2>
                <div class="flex flex-wrap gap-1.5">
                    <span
                        v-for="[code, meaning] in lookups"
                        :key="code"
                        class="rounded px-1.5 py-0.5 text-[11px]"
                        :class="badgeClass(code)"
                        >{{ code }} · {{ meaning }}</span
                    >
                </div>
            </section>

            <details class="rounded-lg border bg-card p-4">
                <summary class="cursor-pointer text-sm font-medium">
                    Full response (tree)
                </summary>
                <div class="mt-3 overflow-x-auto">
                    <JsonTree :value="data" />
                </div>
            </details>
        </template>
    </div>
</template>
