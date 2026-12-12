<script setup lang="ts">
import { FileCode, Copy, Check } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { ScrollArea } from '@/components/ui/scroll-area';
import type { GeneratedFile } from '@/services/CCSXmlGenerator';
import 'prismjs';
import 'prismjs/themes/prism-tomorrow.min.css';

interface Props {
    files: GeneratedFile[];
    selectedIndex: number;
}

interface Emits {
    (e: 'update:selectedIndex', value: number): void;
}

const props = defineProps<Props>();
defineEmits<Emits>();
const copied = ref(false);

const selectedFile = computed(() => {
    if (props.selectedIndex >= 0 && props.selectedIndex < props.files.length) {
        return props.files[props.selectedIndex];
    }

    return null;
});

const highlightedCode = computed(() => {
    if (!selectedFile.value) {
        return '';
    }

    const Prism = (window as any).Prism;

    if (Prism && Prism.languages && Prism.languages.xml) {
        return Prism.highlight(
            selectedFile.value.content,
            Prism.languages.xml,
            'xml',
        );
    }

    return selectedFile.value.content;
});

watch(
    () => props.selectedIndex,
    () => {
        copied.value = false;
    },
);

function copyToClipboard() {
    if (selectedFile.value) {
        navigator.clipboard.writeText(selectedFile.value.content).then(() => {
            copied.value = true;
            setTimeout(() => {
                copied.value = false;
            }, 2000);
        });
    }
}
</script>

<template>
    <div class="flex h-full flex-col gap-4">
        <!-- File List -->
        <div class="space-y-2">
            <h3
                class="flex items-center gap-2 text-sm font-semibold text-slate-900 dark:text-slate-100"
            >
                <FileCode class="h-4 w-4" />
                Generated Files
            </h3>
            <ScrollArea
                class="h-48 rounded-lg border border-slate-200 bg-slate-50 dark:border-slate-700 dark:bg-slate-900"
            >
                <div class="space-y-1 p-4">
                    <button
                        v-for="(file, index) in props.files"
                        :key="file.filename"
                        @click="$emit('update:selectedIndex', index)"
                        :class="[
                            'block w-full truncate rounded px-3 py-2 text-left text-sm transition-colors',
                            index === props.selectedIndex
                                ? 'bg-blue-100 text-blue-900 dark:bg-blue-900/40 dark:text-blue-200'
                                : 'text-slate-700 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800',
                        ]"
                        :title="file.filename"
                    >
                        {{ file.filename }}
                    </button>
                </div>
            </ScrollArea>
        </div>

        <!-- XML Preview -->
        <div v-if="selectedFile" class="flex flex-1 flex-col gap-2">
            <div class="flex items-center justify-between">
                <h3
                    class="text-sm font-semibold text-slate-900 dark:text-slate-100"
                >
                    Preview
                </h3>
                <Button
                    @click="copyToClipboard"
                    variant="outline"
                    size="sm"
                    class="h-8 gap-2"
                >
                    <Copy v-if="!copied" class="h-4 w-4" />
                    <Check v-else class="h-4 w-4 text-green-600" />
                    <span class="text-xs">{{
                        copied ? 'Copied' : 'Copy'
                    }}</span>
                </Button>
            </div>
            <ScrollArea
                class="flex-1 rounded-lg border border-slate-200 bg-slate-950 dark:border-slate-700"
            >
                <pre
                    class="p-4 text-xs leading-relaxed"
                ><code class="language-xml" v-html="highlightedCode" /></pre>
            </ScrollArea>
        </div>

        <div
            v-else
            class="flex flex-1 items-center justify-center rounded-lg border border-dashed border-slate-300 bg-slate-50 dark:border-slate-700 dark:bg-slate-900"
        >
            <p class="text-sm text-slate-500 dark:text-slate-400">
                No file selected
            </p>
        </div>
    </div>
</template>
