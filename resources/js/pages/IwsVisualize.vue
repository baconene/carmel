<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { CheckCircle2, Copy, Download, XCircle } from '@lucide/vue';
import { computed, ref } from 'vue';
import LinkCaller from '@/components/iws/visualize/LinkCaller.vue';
import LinkMap from '@/components/iws/visualize/LinkMap.vue';
import ResponseVisual from '@/components/iws/visualize/ResponseVisual.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { createLinkTree, provideLinkTree } from '@/composables/useLinkTree';
import { formatDate, parseBody } from '@/lib/responseAnalysis';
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

// links called from this run (shared by the map and the Links list)
const linkTree = createLinkTree(props.run);
provideLinkTree(linkTree);

const data = computed(() =>
    parseBody(
        props.run.response_body,
        props.run.response_headers?.['content-type'] ?? '',
    ),
);

const title = computed(
    () =>
        props.run.test_case?.name ??
        `${props.run.http_method} ${props.run.url.split('?')[0].split('/').slice(-2).join('/')}`,
);

function statusClass(s: number | null | undefined): string {
    if (!s) {
        return 'bg-slate-500';
    }

    return s < 300 ? 'bg-emerald-600' : s < 500 ? 'bg-amber-600' : 'bg-red-600';
}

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
                <Badge
                    :class="[
                        statusClass(run.status_code),
                        'border-transparent text-white',
                    ]"
                >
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

        <ResponseVisual v-else :data="data" />

        <!-- links in the response: a map of the calls, then the list -->
        <LinkMap :title="title" />
        <LinkCaller node-id="root" :env-name="run.environment?.name" />
    </div>
</template>
