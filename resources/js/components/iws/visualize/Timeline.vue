<script setup lang="ts">
import { computed } from 'vue';
import {
    badgeClass,
    barClass,
    displayValue,
    formatDate,
    hasTime,
    wallClock,
} from '@/lib/responseAnalysis';
import type { Collection } from '@/lib/responseAnalysis';

const props = defineProps<{
    collection: Collection;
    lookups: Map<string, string>;
}>();

type Item = {
    when: Date;
    instant: number;
    raw: string;
    row: Record<string, unknown>;
};

// newest first, grouped by calendar day
const groups = computed(() => {
    const col = props.collection.dateColumn;

    if (!col) {
        return [];
    }

    const items: Item[] = props.collection.flat
        .map((row) => ({ raw: String(row[col] ?? ''), row }))
        // sort by the real instant, show the wall-clock time CCS recorded
        .map((x) => ({
            ...x,
            instant: Date.parse(x.raw),
            when: wallClock(x.raw) ?? new Date(NaN),
        }))
        .filter((x) => !Number.isNaN(x.when.getTime()))
        .sort((a, b) => (b.instant || 0) - (a.instant || 0));

    const byDay = new Map<string, Item[]>();

    for (const item of items) {
        const day = item.when.toLocaleDateString(undefined, {
            weekday: 'short',
            year: 'numeric',
            month: 'short',
            day: 'numeric',
        });
        byDay.set(day, [...(byDay.get(day) ?? []), item]);
    }

    return [...byDay.entries()];
});

function time(item: Item): string {
    return hasTime(item.raw)
        ? item.when.toLocaleTimeString(undefined, {
              hour: 'numeric',
              minute: '2-digit',
          })
        : '';
}

function title(row: Record<string, unknown>): string {
    const c = props.collection.titleColumn;

    return c ? displayValue(row[c], props.lookups) : '';
}
</script>

<template>
    <div v-if="!groups.length" class="text-sm text-muted-foreground">
        No dated rows.
    </div>
    <ol v-else class="space-y-6">
        <li v-for="[day, items] in groups" :key="day">
            <div
                class="sticky top-0 z-10 mb-2 bg-background/95 py-1 text-xs font-semibold text-muted-foreground backdrop-blur"
            >
                {{ day }}
            </div>
            <ol class="relative ml-2 space-y-3 border-l pl-5">
                <li v-for="(item, i) in items" :key="i" class="relative">
                    <span
                        class="absolute top-1.5 -left-[1.6rem] size-2.5 rounded-full ring-4 ring-background"
                        :class="
                            collection.badgeColumn
                                ? barClass(item.row[collection.badgeColumn])
                                : 'bg-primary'
                        "
                    />
                    <div class="flex flex-wrap items-center gap-2">
                        <span
                            v-if="time(item)"
                            class="font-mono text-[11px] text-muted-foreground"
                            >{{ time(item) }}</span
                        >
                        <span
                            v-if="
                                collection.badgeColumn &&
                                item.row[collection.badgeColumn]
                            "
                            class="rounded px-1.5 py-0.5 text-[11px]"
                            :class="
                                badgeClass(item.row[collection.badgeColumn])
                            "
                            >{{
                                displayValue(
                                    item.row[collection.badgeColumn],
                                    lookups,
                                )
                            }}</span
                        >
                    </div>
                    <div class="mt-0.5 text-sm font-medium">
                        {{ title(item.row) || formatDate(item.raw) }}
                    </div>
                    <div
                        v-for="c in collection.detailColumns"
                        :key="c"
                        class="text-xs text-muted-foreground"
                    >
                        <template v-if="item.row[c]">{{
                            displayValue(item.row[c], lookups)
                        }}</template>
                    </div>
                </li>
            </ol>
        </li>
    </ol>
</template>
