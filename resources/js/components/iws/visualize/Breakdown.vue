<script setup lang="ts">
import { computed } from 'vue';
import { barClass, countBy, displayValue } from '@/lib/responseAnalysis';
import type { Collection } from '@/lib/responseAnalysis';

const props = defineProps<{
    collection: Collection;
    lookups: Map<string, string>;
}>();

// only fields that actually split the rows (two or more values)
const fields = computed(() =>
    props.collection.categoryColumns
        .map((col) => ({ col, counts: countBy(props.collection.flat, col) }))
        .filter((f) => f.counts.length > 1),
);
</script>

<template>
    <div v-if="!fields.length" class="text-sm text-muted-foreground">
        No category fields to break down.
    </div>
    <div v-else class="grid gap-6 md:grid-cols-2">
        <section v-for="f in fields" :key="f.col" class="space-y-2">
            <h3 class="text-xs font-semibold text-muted-foreground">
                By {{ f.col }}
            </h3>
            <ul class="space-y-1.5">
                <li v-for="[value, n] in f.counts" :key="value" class="text-xs">
                    <div class="flex justify-between gap-2">
                        <span class="truncate">{{
                            displayValue(value, lookups)
                        }}</span>
                        <span class="font-mono text-muted-foreground"
                            >{{ n }} ·
                            {{
                                Math.round((n / collection.flat.length) * 100)
                            }}%</span
                        >
                    </div>
                    <div class="mt-0.5 h-2 rounded bg-muted">
                        <div
                            class="h-2 rounded"
                            :class="barClass(value)"
                            :style="{
                                width: `${(n / f.counts[0][1]) * 100}%`,
                            }"
                        />
                    </div>
                </li>
            </ul>
        </section>
    </div>
</template>
