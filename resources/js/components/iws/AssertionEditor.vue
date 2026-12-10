<script setup lang="ts">
import { Plus, X } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { Assertion, AssertionType } from '@/types/iws';

const model = defineModel<Assertion[] | null>({ default: null });

const TYPES: {
    value: AssertionType;
    label: string;
    target?: string;
    expected?: string;
}[] = [
    { value: 'status', label: 'Status is', expected: '200 | 2xx | 200,404' },
    { value: 'duration_max', label: 'Response time ≤ (ms)', expected: '5000' },
    {
        value: 'body_contains',
        label: 'Body contains',
        expected: 'text or {{variable}}',
    },
    {
        value: 'body_not_contains',
        label: 'Body does not contain',
        expected: 'faultstring',
    },
    {
        value: 'json_path_exists',
        label: 'JSON path exists',
        target: 'accounts[0].accountId',
    },
    {
        value: 'json_path_equals',
        label: 'JSON path equals',
        target: 'accounts[0].accountId',
        expected: 'value',
    },
    {
        value: 'json_path_not_equals',
        label: 'JSON path is not',
        target: 'errorInformation.isInError',
        expected: 'true',
    },
    { value: 'header_exists', label: 'Header exists', target: 'Content-Type' },
    {
        value: 'xml_contains',
        label: 'XML element (=value)',
        target: 'accountId',
        expected: 'optional value',
    },
];

const meta = (type: AssertionType) =>
    TYPES.find((t) => t.value === type) ?? TYPES[0];

function list(): Assertion[] {
    return [...(model.value ?? [])];
}

function update(index: number, patch: Partial<Assertion>) {
    const next = list();
    next[index] = { ...next[index], ...patch };
    model.value = next;
}

function add() {
    model.value = [...list(), { type: 'status', expected: '200' }];
}

function remove(index: number) {
    const next = list();
    next.splice(index, 1);
    model.value = next;
}

const selectClass =
    'h-8 rounded-md border border-input bg-transparent px-2 text-xs shadow-xs outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30';
</script>

<template>
    <div class="space-y-2">
        <p v-if="!model?.length" class="text-xs text-muted-foreground">
            No assertions. A 2xx response will count as a pass.
        </p>
        <div
            v-for="(a, index) in model ?? []"
            :key="index"
            class="flex items-center gap-2"
        >
            <select
                :value="a.type"
                :class="[selectClass, 'w-48']"
                aria-label="Assertion type"
                @change="
                    update(index, {
                        type: ($event.target as HTMLSelectElement)
                            .value as AssertionType,
                    })
                "
            >
                <option v-for="t in TYPES" :key="t.value" :value="t.value">
                    {{ t.label }}
                </option>
            </select>
            <Input
                v-if="meta(a.type).target"
                :model-value="a.target ?? ''"
                :placeholder="meta(a.type).target"
                class="h-8 flex-1 font-mono text-xs"
                aria-label="Target"
                @update:model-value="update(index, { target: String($event) })"
            />
            <Input
                v-if="meta(a.type).expected"
                :model-value="a.expected ?? ''"
                :placeholder="meta(a.type).expected"
                class="h-8 flex-1 font-mono text-xs"
                aria-label="Expected"
                @update:model-value="
                    update(index, { expected: String($event) })
                "
            />
            <Button
                variant="ghost"
                size="icon-sm"
                aria-label="Remove assertion"
                @click="remove(index)"
            >
                <X />
            </Button>
        </div>
        <Button variant="outline" size="sm" @click="add">
            <Plus />
            Add assertion
        </Button>
    </div>
</template>
