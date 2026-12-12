<script setup lang="ts">
import { ArrowDown, ArrowUp, Search } from '@lucide/vue';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { badgeClass, displayValue, isDateLike } from '@/lib/responseAnalysis';
import type { Collection } from '@/lib/responseAnalysis';

const props = defineProps<{
    collection: Collection;
    lookups: Map<string, string>;
}>();

const PAGE = 100;
const search = ref('');
const sortColumn = ref<string | null>(props.collection.dateColumn);
const sortDesc = ref(true);
const shown = ref(PAGE);

const filtered = computed(() => {
    const q = search.value.trim().toLowerCase();
    const rows = q
        ? props.collection.flat.filter((row) =>
              Object.values(row).some((v) =>
                  displayValue(v, props.lookups).toLowerCase().includes(q),
              ),
          )
        : [...props.collection.flat];

    const col = sortColumn.value;

    if (col) {
        rows.sort((a, b) => {
            const x = a[col];
            const y = b[col];
            let cmp: number;

            if (typeof x === 'number' && typeof y === 'number') {
                cmp = x - y;
            } else if (isDateLike(x) && isDateLike(y)) {
                cmp = Date.parse(String(x)) - Date.parse(String(y));
            } else {
                cmp = String(x ?? '').localeCompare(
                    String(y ?? ''),
                    undefined,
                    {
                        numeric: true,
                    },
                );
            }

            return sortDesc.value ? -cmp : cmp;
        });
    }

    return rows;
});

function sortBy(col: string) {
    if (sortColumn.value === col) {
        sortDesc.value = !sortDesc.value;
    } else {
        sortColumn.value = col;
        sortDesc.value = false;
    }
}

function label(col: string): string {
    return col.split('.').pop() ?? col;
}
</script>

<template>
    <div class="space-y-2">
        <div class="relative max-w-xs">
            <Search
                class="absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
            />
            <Input
                v-model="search"
                class="h-8 pl-8"
                placeholder="Filter rows…"
                aria-label="Filter rows"
            />
        </div>
        <div class="overflow-x-auto rounded-md border">
            <table class="w-full text-xs">
                <thead class="bg-muted/50">
                    <tr>
                        <th
                            v-for="col in collection.columns"
                            :key="col"
                            class="px-3 py-2 text-left font-medium whitespace-nowrap"
                            :title="col"
                        >
                            <button
                                type="button"
                                class="inline-flex items-center gap-1 hover:text-foreground"
                                @click="sortBy(col)"
                            >
                                {{ label(col) }}
                                <ArrowDown
                                    v-if="sortColumn === col && sortDesc"
                                    class="size-3"
                                />
                                <ArrowUp
                                    v-else-if="sortColumn === col"
                                    class="size-3"
                                />
                            </button>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="(row, i) in filtered.slice(0, shown)"
                        :key="i"
                        class="border-t align-top hover:bg-muted/30"
                    >
                        <td
                            v-for="col in collection.columns"
                            :key="col"
                            class="max-w-[24rem] px-3 py-1.5"
                        >
                            <span
                                v-if="
                                    collection.categoryColumns.includes(col) &&
                                    row[col] !== undefined &&
                                    row[col] !== ''
                                "
                                class="inline-block rounded px-1.5 py-0.5 whitespace-nowrap"
                                :class="badgeClass(row[col])"
                                >{{ displayValue(row[col], lookups) }}</span
                            >
                            <span
                                v-else
                                class="break-words"
                                :class="{
                                    'whitespace-nowrap': isDateLike(row[col]),
                                    'font-mono': typeof row[col] === 'number',
                                }"
                                >{{ displayValue(row[col], lookups) }}</span
                            >
                        </td>
                    </tr>
                    <tr v-if="!filtered.length">
                        <td
                            :colspan="collection.columns.length"
                            class="px-3 py-4 text-center text-muted-foreground"
                        >
                            No rows match.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div class="flex items-center gap-2 text-xs text-muted-foreground">
            Showing {{ Math.min(shown, filtered.length) }} of
            {{ filtered.length }}
            <Button
                v-if="shown < filtered.length"
                variant="outline"
                size="sm"
                @click="shown += PAGE"
                >Show more</Button
            >
        </div>
    </div>
</template>
