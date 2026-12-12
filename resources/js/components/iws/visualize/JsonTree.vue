<script setup lang="ts">
import { ChevronDown, ChevronRight } from '@lucide/vue';
import { computed, ref } from 'vue';
import { isPlainObject } from '@/lib/responseAnalysis';

defineOptions({ name: 'JsonTree' });

const props = withDefaults(
    defineProps<{ value: unknown; name?: string | number; depth?: number }>(),
    { name: undefined, depth: 0 },
);

const open = ref(props.depth < 2);

const entries = computed<[string | number, unknown][]>(() => {
    if (Array.isArray(props.value)) {
        return props.value.map((v, i) => [i, v]);
    }

    return isPlainObject(props.value) ? Object.entries(props.value) : [];
});

const isBranch = computed(
    () => Array.isArray(props.value) || isPlainObject(props.value),
);

const summary = computed(() =>
    Array.isArray(props.value)
        ? `[${props.value.length}]`
        : `{${entries.value.length}}`,
);

const leafClass = computed(() => {
    const v = props.value;

    if (typeof v === 'number') {
        return 'text-sky-700 dark:text-sky-300';
    }

    if (typeof v === 'boolean') {
        return 'text-violet-700 dark:text-violet-300';
    }

    if (v === null) {
        return 'text-muted-foreground italic';
    }

    return 'text-emerald-700 dark:text-emerald-300';
});
</script>

<template>
    <div class="font-mono text-xs leading-5">
        <template v-if="isBranch">
            <button
                type="button"
                class="inline-flex items-center gap-0.5 hover:text-foreground"
                @click="open = !open"
            >
                <ChevronDown v-if="open" class="size-3" />
                <ChevronRight v-else class="size-3" />
                <span v-if="name !== undefined" class="font-medium"
                    >{{ name }}:</span
                >
                <span class="text-muted-foreground">{{ summary }}</span>
            </button>
            <div v-if="open" class="ml-3 border-l pl-3">
                <JsonTree
                    v-for="[k, v] in entries"
                    :key="k"
                    :name="k"
                    :value="v"
                    :depth="depth + 1"
                />
            </div>
        </template>
        <div v-else class="break-all">
            <span v-if="name !== undefined" class="font-medium"
                >{{ name }}:
            </span>
            <span :class="leafClass">{{
                value === null ? 'null' : JSON.stringify(value)
            }}</span>
        </div>
    </div>
</template>
