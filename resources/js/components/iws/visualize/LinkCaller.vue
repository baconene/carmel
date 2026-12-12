<script setup lang="ts">
import {
    ChevronDown,
    ChevronRight,
    ExternalLink,
    Link2,
    Loader2,
    Play,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import ResponseVisual from '@/components/iws/visualize/ResponseVisual.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { isCallable, linkLabel, useLinkTree } from '@/composables/useLinkTree';
import type { LinkNode } from '@/composables/useLinkTree';
import { parseBody } from '@/lib/responseAnalysis';

/**
 * The links under one node of the link tree (the page's run, or a called
 * link), with Call buttons. Each result is visualized and gets its own
 * LinkCaller, so you can keep drilling down (account -> bills -> bill
 * details -> …). State lives in the shared link tree, so the map shows the
 * same calls.
 */
defineOptions({ name: 'LinkCaller' });

const props = withDefaults(
    defineProps<{ nodeId: string; envName?: string | null }>(),
    { envName: null },
);

const MAX_DEPTH = 6;

const tree = useLinkTree();
const node = computed(() => tree.nodes[props.nodeId]);
const depth = computed(() => node.value?.depth ?? 0);
const children = computed<LinkNode[]>(() =>
    (node.value?.children ?? [])
        .map((id) => tree.nodes[id])
        .filter((n): n is LinkNode => !!n && !!n.link),
);
const callableCount = computed(
    () => children.value.filter((c) => isCallable(c.link!)).length,
);

const callingAll = ref(false);
async function callAll() {
    callingAll.value = true;

    try {
        await tree.callChildren(props.nodeId);
    } finally {
        callingAll.value = false;
    }
}

function data(n: LinkNode): unknown {
    return parseBody(
        n.run?.response_body,
        n.run?.response_headers?.['content-type'] ?? '',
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
        v-if="children.length"
        class="space-y-3 rounded-lg border bg-card p-4"
        :class="{ 'bg-muted/20': depth > 0 }"
    >
        <div class="flex flex-wrap items-center gap-2">
            <h2 class="flex items-center gap-1.5 font-medium">
                <Link2 class="size-4" />
                {{ depth ? 'Links in this result' : 'Links in this response' }}
            </h2>
            <span class="text-xs text-muted-foreground"
                >{{ children.length }} · {{ callableCount }} callable</span
            >
            <Button
                v-if="callableCount > 1"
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
                v-for="child in children"
                :id="`link-${child.id}`"
                :key="child.id"
                class="scroll-mt-4 rounded-md border"
            >
                <div class="flex flex-wrap items-center gap-2 px-3 py-2">
                    <button
                        v-if="child.run || child.error"
                        type="button"
                        class="text-muted-foreground"
                        :aria-label="
                            child.open ? 'Hide response' : 'Show response'
                        "
                        @click="child.open = !child.open"
                    >
                        <ChevronDown v-if="child.open" class="size-4" />
                        <ChevronRight v-else class="size-4" />
                    </button>
                    <span class="font-medium">{{
                        linkLabel(child.link!).name
                    }}</span>
                    <Badge variant="outline" class="font-mono text-[10px]">{{
                        child.link!.method
                    }}</Badge>
                    <template v-if="child.run">
                        <Badge
                            :class="[
                                statusClass(child.run.status_code),
                                'border-transparent text-white',
                            ]"
                            >{{ child.run.status_code ?? 'No response' }}</Badge
                        >
                        <span class="text-xs text-muted-foreground"
                            >{{ child.run.duration_ms }} ms</span
                        >
                    </template>
                    <div class="ml-auto flex gap-1">
                        <Button
                            v-if="child.run"
                            as="a"
                            :href="`/tools/iws-tester/runs/${child.run.id}/visualize`"
                            target="_blank"
                            rel="noopener"
                            variant="ghost"
                            size="sm"
                            title="Open this response in its own tab"
                            ><ExternalLink /> Open</Button
                        >
                        <Button
                            v-if="isCallable(child.link!)"
                            variant="outline"
                            size="sm"
                            :disabled="child.loading"
                            @click="tree.call(child.id)"
                        >
                            <Loader2
                                v-if="child.loading"
                                class="animate-spin"
                            />
                            <Play v-else />
                            {{ child.run ? 'Call again' : 'Call' }}
                        </Button>
                        <span
                            v-else
                            class="self-center text-[11px] text-muted-foreground"
                            >writes data · not called</span
                        >
                    </div>
                </div>
                <p
                    v-if="linkLabel(child.link!).ids"
                    class="px-3 text-xs text-muted-foreground"
                >
                    {{ linkLabel(child.link!).ids }}
                </p>
                <p
                    class="truncate px-3 pb-2 font-mono text-[11px] text-muted-foreground"
                    :title="child.link!.href"
                >
                    {{ child.link!.href }}
                </p>

                <div
                    v-if="child.open && (child.run || child.error)"
                    class="space-y-3 border-t p-3"
                >
                    <p
                        v-if="child.error || child.run?.error"
                        class="rounded-md bg-red-50 px-3 py-2 text-xs text-red-800 dark:bg-red-950/40 dark:text-red-200"
                    >
                        {{ child.error || child.run?.error }}
                    </p>
                    <details v-if="child.run?.request_body" class="text-xs">
                        <summary class="cursor-pointer text-muted-foreground">
                            Body sent
                        </summary>
                        <pre
                            class="mt-1 overflow-x-auto rounded bg-muted/50 p-2 font-mono text-[11px]"
                            >{{ child.run.request_body }}</pre>
                    </details>
                    <template v-if="child.run">
                        <ResponseVisual
                            v-if="data(child) !== null"
                            :data="data(child)"
                        />
                        <pre
                            v-else-if="child.run.response_body"
                            class="max-h-80 overflow-auto font-mono text-xs break-all whitespace-pre-wrap"
                            >{{ child.run.response_body }}</pre>
                        <p v-else class="text-xs text-muted-foreground">
                            Empty response.
                        </p>

                        <!-- the result's own links: keep drilling down -->
                        <LinkCaller
                            v-if="depth < MAX_DEPTH"
                            :node-id="child.id"
                        />
                        <p
                            v-else-if="child.children.length"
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
