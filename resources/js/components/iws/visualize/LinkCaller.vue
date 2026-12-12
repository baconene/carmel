<script setup lang="ts">
import {
    ChevronDown,
    ChevronRight,
    ExternalLink,
    Link2,
    Loader2,
    Play,
} from '@lucide/vue';
import { computed, reactive, ref } from 'vue';
import ResponseVisual from '@/components/iws/visualize/ResponseVisual.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ApiError, useIwsApi } from '@/composables/useIwsApi';
import { collectLinks } from '@/lib/iwsLinks';
import type { ResponseLink } from '@/lib/iwsLinks';
import { parseBody } from '@/lib/responseAnalysis';
import type { IwsRun } from '@/types/iws';

/**
 * The links in one response, with Call buttons. Each result is visualized
 * and gets its own LinkCaller, so you can keep drilling down (account ->
 * bills -> bill details -> …) up to MAX_DEPTH levels.
 */
defineOptions({ name: 'LinkCaller' });

const props = withDefaults(
    defineProps<{
        runId: number;
        body: string | null;
        envName?: string | null;
        depth?: number;
    }>(),
    { envName: null, depth: 0 },
);

const MAX_DEPTH = 6;
// same prefixes as the server (OpenApiImporter::MUTATING_PREFIXES)
const WRITES =
    /^(update|create|add|delete|remove|link|set|cancel|stop|start|insert|save)/i;

const api = useIwsApi();

const links = computed<ResponseLink[]>(() => [
    ...collectLinks(props.body ?? '').values(),
]);

function operation(link: ResponseLink): string {
    return (
        link.href.split('?')[0].split('/').filter(Boolean).pop() ?? link.href
    );
}

function callable(link: ResponseLink): boolean {
    return (
        (link.method === 'GET' || link.method === 'POST') &&
        !WRITES.test(operation(link))
    );
}

const callableLinks = computed(() => links.value.filter(callable));

/** "billDetails · billId 549134324111" so repeated rels can be told apart. */
function linkLabel(link: ResponseLink): { name: string; ids: string } {
    const ids = Object.entries(link.fields)
        .filter(([, v]) => v !== '')
        .slice(0, 2)
        .map(([k, v]) => `${k} ${v}`)
        .join(' · ');

    return { name: link.rel ?? operation(link), ids };
}

type Followed = {
    loading: boolean;
    run: IwsRun | null;
    error: string;
    open: boolean;
};
const followed = reactive<Record<string, Followed>>({});
const callingAll = ref(false);

async function call(link: ResponseLink) {
    followed[link.href] = { loading: true, run: null, error: '', open: true };

    try {
        followed[link.href].run = await api.followLink(
            props.runId,
            link.href,
            link.method === 'POST' ? 'POST' : 'GET',
            link.fields,
        );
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
        for (const link of callableLinks.value) {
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

function statusClass(s: number | null | undefined): string {
    if (!s) {
        return 'bg-slate-500';
    }

    return s < 300 ? 'bg-emerald-600' : s < 500 ? 'bg-amber-600' : 'bg-red-600';
}
</script>

<template>
    <section
        v-if="links.length"
        class="space-y-3 rounded-lg border bg-card p-4"
        :class="{ 'bg-muted/20': depth > 0 }"
    >
        <div class="flex flex-wrap items-center gap-2">
            <h2 class="flex items-center gap-1.5 font-medium">
                <Link2 class="size-4" />
                {{ depth ? 'Links in this result' : 'Links in this response' }}
            </h2>
            <span class="text-xs text-muted-foreground"
                >{{ links.length }} · {{ callableLinks.length }} callable</span
            >
            <Button
                v-if="callableLinks.length > 1"
                size="sm"
                class="ml-auto"
                :disabled="callingAll"
                @click="callAll"
            >
                <Loader2 v-if="callingAll" class="animate-spin" />
                <Play v-else />
                Call all
            </Button>
        </div>
        <p v-if="depth === 0" class="text-xs text-muted-foreground">
            Calls go to {{ envName ?? 'this environment' }} with its saved login
            and are kept in History. POST links send
            <code>{"input": …}</code> with the ids this request was made with
            plus the link's own fields. Links that write data aren't called.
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
                            followed[link.href].open = !followed[link.href].open
                        "
                    >
                        <ChevronDown
                            v-if="followed[link.href].open"
                            class="size-4"
                        />
                        <ChevronRight v-else class="size-4" />
                    </button>
                    <span class="font-medium">{{ linkLabel(link).name }}</span>
                    <Badge variant="outline" class="font-mono text-[10px]">{{
                        link.method
                    }}</Badge>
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
                            >{{ followed[link.href].run!.duration_ms }} ms</span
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
                            v-if="callable(link)"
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
                                followed[link.href]?.run ? 'Call again' : 'Call'
                            }}
                        </Button>
                        <span
                            v-else
                            class="self-center text-[11px] text-muted-foreground"
                            >writes data · not called</span
                        >
                    </div>
                </div>
                <p
                    v-if="linkLabel(link).ids"
                    class="px-3 text-xs text-muted-foreground"
                >
                    {{ linkLabel(link).ids }}
                </p>
                <p
                    class="truncate px-3 pb-2 font-mono text-[11px] text-muted-foreground"
                    :title="link.href"
                >
                    {{ link.href }}
                </p>

                <div
                    v-if="
                        followed[link.href]?.open &&
                        (followed[link.href].run || followed[link.href].error)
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
                    <details
                        v-if="followed[link.href].run?.request_body"
                        class="text-xs"
                    >
                        <summary class="cursor-pointer text-muted-foreground">
                            Body sent
                        </summary>
                        <pre
                            class="mt-1 overflow-x-auto rounded bg-muted/50 p-2 font-mono text-[11px]"
                            >{{ followed[link.href].run!.request_body }}</pre>
                    </details>
                    <template v-if="followed[link.href].run">
                        <ResponseVisual
                            v-if="followedData(followed[link.href]) !== null"
                            :data="followedData(followed[link.href])"
                        />
                        <pre
                            v-else-if="followed[link.href].run!.response_body"
                            class="max-h-80 overflow-auto font-mono text-xs break-all whitespace-pre-wrap"
                            >{{ followed[link.href].run!.response_body }}</pre>
                        <p v-else class="text-xs text-muted-foreground">
                            Empty response.
                        </p>

                        <!-- the result's own links: keep drilling down -->
                        <LinkCaller
                            v-if="depth < MAX_DEPTH"
                            :run-id="followed[link.href].run!.id"
                            :body="followed[link.href].run!.response_body"
                            :depth="depth + 1"
                        />
                        <p
                            v-else-if="
                                collectLinks(
                                    followed[link.href].run!.response_body ??
                                        '',
                                ).size
                            "
                            class="text-xs text-muted-foreground"
                        >
                            More links inside: use Open to keep going in a new
                            tab.
                        </p>
                    </template>
                </div>
            </li>
        </ul>
    </section>
</template>
