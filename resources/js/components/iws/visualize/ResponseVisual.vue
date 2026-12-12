<script setup lang="ts">
import { ChartBar, ChartGantt, Table2 } from '@lucide/vue';
import { computed, reactive } from 'vue';
import Breakdown from '@/components/iws/visualize/Breakdown.vue';
import DataTable from '@/components/iws/visualize/DataTable.vue';
import JsonTree from '@/components/iws/visualize/JsonTree.vue';
import Timeline from '@/components/iws/visualize/Timeline.vue';
import { Button } from '@/components/ui/button';
import {
    badgeClass,
    displayValue,
    findCollections,
    findLookups,
    isLookup,
    summaryFields,
} from '@/lib/responseAnalysis';

/**
 * A parsed response shown as summary cards, a table/timeline/breakdown per
 * list, the code meanings it carries, and the full tree. Used for the run on
 * the Visualize page and for each link followed from it.
 */
const props = defineProps<{ data: unknown }>();

const collections = computed(() => findCollections(props.data));
const lookups = computed(() => findLookups(collections.value));
const summary = computed(() => summaryFields(props.data));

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

function label(path: string): string {
    return path.split('.').pop() ?? path;
}
</script>

<template>
    <div class="space-y-6">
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
                            viewFor(c.path) === 'table' ? 'secondary' : 'ghost'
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
    </div>
</template>
