<script setup lang="ts">
import { CheckCircle2, Copy, ExternalLink, XCircle } from '@lucide/vue';
import { computed, ref } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { collectLinks, splitHrefs } from '@/lib/iwsLinks';
import type { ResponseLink } from '@/lib/iwsLinks';
import type { IwsRun } from '@/types/iws';

const props = defineProps<{ run: IwsRun | null; running?: boolean }>();
const emit = defineEmits<{ follow: [link: ResponseLink] }>();

const tab = ref<'body' | 'assertions' | 'headers' | 'request'>('body');

const prettyBody = computed(() => {
    const body = props.run?.response_body ?? '';
    const type = props.run?.response_headers?.['content-type'] ?? '';

    if (type.includes('json') || /^\s*[[{]/.test(body)) {
        try {
            return JSON.stringify(JSON.parse(body), null, 2);
        } catch {
            return body;
        }
    }

    if (/^\s*</.test(body)) {
        return formatXml(body);
    }

    return body;
});

function formatXml(xml: string): string {
    let indent = 0;

    return xml
        .replace(/>\s*</g, '><')
        .replace(/></g, '>\n<')
        .split('\n')
        .map((line) => {
            if (/^<\/\w/.test(line)) {
                indent = Math.max(indent - 1, 0);
            }

            const out = '  '.repeat(indent) + line;

            if (
                /^<\w[^>]*[^/]>.*$/.test(line) &&
                !/<\/\w[^>]*>$/.test(line) &&
                !line.startsWith('<?')
            ) {
                indent++;
            }

            return out;
        })
        .join('\n');
}

// drill-down links in a JSON body ({ href, method, ...ids }) become clickable
const links = computed(() => collectLinks(props.run?.response_body ?? ''));
const segments = computed(() => splitHrefs(prettyBody.value, links.value));

function follow(href: string) {
    const link = links.value.get(href);

    if (link) {
        emit('follow', link);
    }
}

const assertionSummary = computed(() => {
    const results = props.run?.assertion_results ?? [];

    return {
        total: results.length,
        passed: results.filter((r) => r.passed).length,
    };
});

const statusClass = computed(() => {
    const s = props.run?.status_code;

    if (!s) {
        return 'bg-slate-500';
    }

    if (s < 300) {
        return 'bg-emerald-600';
    }

    if (s < 500) {
        return 'bg-amber-600';
    }

    return 'bg-red-600';
});

const copied = ref(false);
async function copyBody() {
    await navigator.clipboard.writeText(prettyBody.value);
    copied.value = true;
    setTimeout(() => (copied.value = false), 1500);
}

const tabs = [
    { id: 'body', label: 'Body' },
    { id: 'assertions', label: 'Assertions' },
    { id: 'headers', label: 'Headers' },
    { id: 'request', label: 'Request sent' },
] as const;
</script>

<template>
    <div class="flex min-h-0 flex-col rounded-lg border bg-card">
        <div v-if="running" class="p-6 text-sm text-muted-foreground">
            Sending request…
        </div>
        <div v-else-if="!run" class="p-6 text-sm text-muted-foreground">
            Run the request to see the response here.
        </div>
        <template v-else>
            <div class="flex flex-wrap items-center gap-2 border-b px-4 py-3">
                <Badge :class="[statusClass, 'border-transparent text-white']">
                    {{ run.status_code ?? 'No response' }}
                </Badge>
                <span class="text-xs text-muted-foreground"
                    >{{ run.duration_ms }} ms</span
                >
                <Badge
                    v-if="run.passed"
                    class="border-transparent bg-emerald-600 text-white"
                >
                    <CheckCircle2 /> Passed
                </Badge>
                <Badge v-else variant="destructive"><XCircle /> Failed</Badge>
                <span
                    v-if="assertionSummary.total"
                    class="text-xs text-muted-foreground"
                >
                    {{ assertionSummary.passed }}/{{ assertionSummary.total }}
                    assertions
                </span>
                <span
                    class="ml-auto truncate font-mono text-xs text-muted-foreground"
                    :title="run.url"
                >
                    {{ run.http_method }} {{ run.url }}
                </span>
            </div>

            <div
                v-if="run.error"
                class="border-b bg-red-50 px-4 py-2 text-xs text-red-800 dark:bg-red-950/40 dark:text-red-200"
            >
                {{ run.error }}
            </div>

            <div class="flex gap-1 border-b px-2">
                <button
                    v-for="t in tabs"
                    :key="t.id"
                    type="button"
                    class="border-b-2 px-3 py-2 text-xs font-medium"
                    :class="
                        tab === t.id
                            ? 'border-primary text-foreground'
                            : 'border-transparent text-muted-foreground'
                    "
                    @click="tab = t.id"
                >
                    {{ t.label }}
                </button>
                <Button
                    v-if="run.id && run.response_body"
                    as="a"
                    :href="`/tools/iws-tester/runs/${run.id}/visualize`"
                    target="_blank"
                    rel="noopener"
                    variant="ghost"
                    size="sm"
                    class="my-1 ml-auto"
                    title="Open this response as tables, a timeline and breakdowns in a new tab"
                >
                    <ExternalLink /> Visualize
                </Button>
                <Button
                    v-if="tab === 'body'"
                    variant="ghost"
                    size="sm"
                    class="my-1"
                    :class="{ 'ml-auto': !(run.id && run.response_body) }"
                    @click="copyBody"
                >
                    <Copy /> {{ copied ? 'Copied' : 'Copy' }}
                </Button>
            </div>

            <div class="min-h-0 flex-1 overflow-auto">
                <template v-if="tab === 'body'">
                    <p
                        v-if="links.size"
                        class="border-b px-4 py-1.5 text-[11px] text-muted-foreground"
                    >
                        {{ links.size }} link{{ links.size === 1 ? '' : 's' }}
                        in this response. Click an href to open it in a new
                        request tab (GET links are sent straight away).
                    </p>
                    <pre
                        class="p-4 font-mono text-xs break-all whitespace-pre-wrap"
                    ><template v-if="!prettyBody">(empty body)</template><template v-for="(s, i) in segments" v-else :key="i"><button v-if="'href' in s" type="button" class="cursor-pointer text-blue-600 underline decoration-dotted underline-offset-2 hover:decoration-solid dark:text-blue-400" :title="`Open ${links.get(s.href)?.method} ${s.href} in a new tab`" @click="follow(s.href)">{{ s.href }}</button><template v-else>{{ s.text }}</template></template></pre>
                </template>

                <ul v-else-if="tab === 'assertions'" class="divide-y">
                    <li
                        v-if="!run.assertion_results?.length"
                        class="p-4 text-xs text-muted-foreground"
                    >
                        No assertions on this request.
                    </li>
                    <li
                        v-for="(r, i) in run.assertion_results ?? []"
                        :key="i"
                        class="flex items-start gap-2 px-4 py-2 text-xs"
                    >
                        <CheckCircle2
                            v-if="r.passed"
                            class="mt-0.5 size-4 shrink-0 text-emerald-600"
                        />
                        <XCircle
                            v-else
                            class="mt-0.5 size-4 shrink-0 text-red-600"
                        />
                        <div>
                            <div class="font-medium">{{ r.message }}</div>
                            <div class="text-muted-foreground">
                                {{ r.type
                                }}<template v-if="r.target">
                                    · {{ r.target }}</template
                                >
                                <template v-if="r.actual !== null">
                                    · actual: {{ r.actual }}</template
                                >
                            </div>
                        </div>
                    </li>
                </ul>

                <table v-else-if="tab === 'headers'" class="w-full text-xs">
                    <tbody>
                        <tr
                            v-for="(v, k) in run.response_headers ?? {}"
                            :key="k"
                            class="border-b"
                        >
                            <td
                                class="px-4 py-1.5 align-top font-mono font-medium"
                            >
                                {{ k }}
                            </td>
                            <td class="px-4 py-1.5 font-mono break-all">
                                {{ v }}
                            </td>
                        </tr>
                    </tbody>
                </table>

                <div v-else class="space-y-3 p-4 text-xs">
                    <div class="font-mono break-all">
                        {{ run.http_method }} {{ run.url }}
                    </div>
                    <table class="w-full">
                        <tbody>
                            <tr
                                v-for="(v, k) in run.request_headers ?? {}"
                                :key="k"
                                class="border-b"
                            >
                                <td class="py-1 pr-4 font-mono font-medium">
                                    {{ k }}
                                </td>
                                <td class="py-1 font-mono break-all">
                                    {{ v }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <pre
                        v-if="run.request_body"
                        class="rounded bg-muted p-3 font-mono whitespace-pre-wrap"
                        >{{ run.request_body }}</pre>
                </div>
            </div>
        </template>
    </div>
</template>
