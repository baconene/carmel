<script setup lang="ts">
import { Plus, X } from '@lucide/vue';
import { ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { KeyValue } from '@/types/iws';

const props = withDefaults(
    defineProps<{
        keyPlaceholder?: string;
        valuePlaceholder?: string;
        secretKeys?: string[];
    }>(),
    {
        keyPlaceholder: 'Key',
        valuePlaceholder: 'Value (supports {{variables}})',
        secretKeys: () => [],
    },
);

const model = defineModel<KeyValue | null>({ default: null });

type Row = { key: string; value: string };
const rows = ref<Row[]>([]);

function toRows(value: KeyValue | null): Row[] {
    return Object.entries(value ?? {}).map(([key, v]) => ({
        key,
        value: v ?? '',
    }));
}

function toObject(list: Row[]): KeyValue {
    const out: KeyValue = {};

    for (const row of list) {
        if (row.key.trim() !== '') {
            out[row.key.trim()] = row.value;
        }
    }

    return out;
}

// re-sync only when the parent swaps the object (e.g. a different test case is selected)
watch(
    () => model.value,
    (value) => {
        if (
            JSON.stringify(toObject(rows.value)) !== JSON.stringify(value ?? {})
        ) {
            rows.value = toRows(value);
        }
    },
    { immediate: true },
);

function emitChange() {
    model.value = toObject(rows.value);
}

function add() {
    rows.value.push({ key: '', value: '' });
}

function remove(index: number) {
    rows.value.splice(index, 1);
    emitChange();
}
</script>

<template>
    <div class="space-y-2">
        <div
            v-for="(row, index) in rows"
            :key="index"
            class="flex items-center gap-2"
        >
            <Input
                v-model="row.key"
                :placeholder="props.keyPlaceholder"
                class="h-8 w-2/5 font-mono text-xs"
                @update:model-value="emitChange"
            />
            <Input
                v-model="row.value"
                :placeholder="props.valuePlaceholder"
                :type="props.secretKeys.includes(row.key) ? 'password' : 'text'"
                class="h-8 flex-1 font-mono text-xs"
                @update:model-value="emitChange"
            />
            <Button
                variant="ghost"
                size="icon-sm"
                :aria-label="`Remove ${row.key || 'row'}`"
                @click="remove(index)"
            >
                <X />
            </Button>
        </div>
        <Button variant="outline" size="sm" @click="add">
            <Plus />
            Add
        </Button>
    </div>
</template>
