<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    CheckCircle2,
    ChevronDown,
    ChevronRight,
    Copy,
    Download,
    ExternalLink,
    Link2,
    Loader2,
    Play,
    XCircle,
} from '@lucide/vue';
import { computed, reactive, ref } from 'vue';
import ResponseVisual from '@/components/iws/visualize/ResponseVisual.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ApiError, useIwsApi } from '@/composables/useIwsApi';
import { collectLinks } from '@/lib/iwsLinks';
import type { ResponseLink } from '@/lib/iwsLinks';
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

const api = useIwsApi();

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

// ---- links in the response: call the GET ones and show what they return ----
const links = computed<ResponseLink[]>(() => [
    ...collectLinks(props.run.response_body ?? '').values(),
]);
const getLinks = computed(() => links.value.filter((l) => l.method === 'GET'));

type Followed = {
    loading: boolean;
    run: IwsRun | null;
    error: string;
    open: boolean;
};
const followed = reactive<Record<string, Followed>>({});
const callingAll = ref(false);

function linkName(link: ResponseLink): string {
    return (
        link.rel ??
        link.href.split('?')[0].split('/').filter(Boolean).pop() ??
        link.href
    );
}

async function call(link: ResponseLink) {
    followed[link.href] = { loading: true, run: null, error: '', open: true };

    try {
        followed[link.href].run = await api.followLink(props.run.id, link.href);
    } catch (e) {
        followed[link.href].error =
            e instanceof ApiError ? e.message : 'The call failed.';
    } finally {
        followed[link.href].loading = false;
    }
}

// one at a time, so CCS isn't hit with a burst of requests
async function callAll() {
    callingAll.value = true;

    try {
        for (const link of getLinks.value) {
            await call(link);
        }
    } finally {
        callingAll.value = false;
    }
}

function followedData(f: Followed): unknown {
    return parseBody(
        f.run?.response_body,
        f.run?.response_headers?.['content-type'] ?? '',
    );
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

        <!-- links in the response: call the GET ones and visualize their responses -->
        <section
            v-if="links.length"
            class="space-y-3 rounded-lg border bg-card p-4"
        >
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="flex items-center gap-1.5 font-medium">
                    <Link2 class="size-4" /> Links in this response
                </h2>
                <span class="text-xs text-muted-foreground"
                    >{{ links.length }} · {{ getLinks.length }} GET</span
                >
                <Button
                    v-if="getLinks.length"
                    size="sm"
                    class="ml-auto"
                    :disabled="callingAll"
                    @click="callAll"
                >
                    <Loader2 v-if="callingAll" class="animate-spin" />
                    <Play v-else />
                    Call all GET links
                </Button>
            </div>
            <p class="text-xs text-muted-foreground">
                Calls go to {{ run.environment?.name ?? 'this environment' }}
                with its saved login and are kept in History. Only GET links are
                called; open others in the tester to send them with a body.
            </p>

            <ul class="space-y-3">
                <li
                    v-for="link in links"
                    :key="link.href"
                    class="rounded-md border"
                >
                    <div class="flex flex-wrap items-center gap-2 px-3 py-2">
                        <button
                            v-if="
                                followed[link.href]?.run ||
                                followed[link.href]?.error
                            "
                            type="button"
                            class="text-muted-foreground"
                            :aria-label="
                                followed[link.href].open
                                    ? 'Hide response'
                                    : 'Show response'
                            "
                            @click="
                                followed[link.href].open =
                                    !followed[link.href].open
                            "
                        >
                            <ChevronDown
                                v-if="followed[link.href].open"
                                class="size-4"
                            />
                            <ChevronRight v-else class="size-4" />
                        </button>
                        <span class="font-medium">{{ linkName(link) }}</span>
                        <Badge
                            variant="outline"
                            class="font-mono text-[10px]"
                            >{{ link.method }}</Badge
                        >
                        <template v-if="followed[link.href]?.run">
                            <Badge
                                :class="[
                                    statusClass(
                                        followed[link.href].run!.status_code,
                                    ),
                                    'border-transparent text-white',
                                ]"
                                >{{
                                    followed[link.href].run!.status_code ??
                                    'No response'
                                }}</Badge
                            >
                            <span class="text-xs text-muted-foreground"
                                >{{
                                    followed[link.href].run!.duration_ms
                                }}
                                ms</span
                            >
                        </template>
                        <div class="ml-auto flex gap-1">
                            <Button
                                v-if="followed[link.href]?.run"
                                as="a"
                                :href="`/tools/iws-tester/runs/${followed[link.href].run!.id}/visualize`"
                                target="_blank"
                                rel="noopener"
                                variant="ghost"
                                size="sm"
                                title="Open this response in its own tab"
                                ><ExternalLink /> Open</Button
                            >
                            <Button
                                v-if="link.method === 'GET'"
                                variant="outline"
                                size="sm"
                                :disabled="followed[link.href]?.loading"
                                @click="call(link)"
                            >
                                <Loader2
                                    v-if="followed[link.href]?.loading"
                                    class="animate-spin"
                                />
                                <Play v-else />
                                {{
                                    followed[link.href]?.run
                                        ? 'Call again'
                                        : 'Call'
                                }}
                            </Button>
                        </div>
                    </div>
                    <p
                        class="truncate px-3 pb-2 font-mono text-[11px] text-muted-foreground"
                        :title="link.href"
                    >
                        {{ link.href }}
                    </p>

                    <div
                        v-if="
                            followed[link.href]?.open &&
                            (followed[link.href].run ||
                                followed[link.href].error)
                        "
                        class="space-y-3 border-t p-3"
                    >
                        <p
                            v-if="
                                followed[link.href].error ||
                                followed[link.href].run?.error
                            "
                            class="rounded-md bg-red-50 px-3 py-2 text-xs text-red-800 dark:bg-red-950/40 dark:text-red-200"
                        >
                            {{
                                followed[link.href].error ||
                                followed[link.href].run?.error
                            }}
                        </p>
                        <template v-if="followed[link.href].run">
                            <ResponseVisual
                                v-if="
                                    followedData(followed[link.href]) !== null
                                "
                                :data="followedData(followed[link.href])"
                            />
                            <pre
                                v-else-if="
                                    followed[link.href].run!.response_body
                                "
                                class="max-h-80 overflow-auto font-mono text-xs break-all whitespace-pre-wrap"
                                >{{
                                    followed[link.href].run!.response_body
                                }}</pre>
                            <p v-else class="text-xs text-muted-foreground">
                                Empty response.
                            </p>
                        </template>
                    </div>
                </li>
            </ul>
        </section>
    </div>
</template>
