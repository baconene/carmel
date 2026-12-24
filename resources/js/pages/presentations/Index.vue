<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Check, Copy, Download, ExternalLink, Globe, Lock } from '@lucide/vue';
import { ref } from 'vue';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

type SubPage = {
    page: string;
    title: string;
    summary: string | null;
    url: string;
    pdf: string | null;
};

type Presentation = {
    slug: string;
    title: string;
    ticket: string | null;
    summary: string | null;
    public: boolean;
    url: string;
    slides: string | null;
    pdf: string | null;
    updated: string;
    size: number;
    pages: SubPage[];
};

defineProps<{ presentations: Presentation[] }>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Presentations', href: '/library/presentations' },
        ],
    },
});

const copied = ref<string | null>(null);
const saving = ref<string | null>(null);

async function copyLink(item: Presentation): Promise<void> {
    try {
        await navigator.clipboard.writeText(item.url);
        copied.value = item.slug;
        setTimeout(() => (copied.value = null), 1800);
    } catch {
        window.prompt('Copy this link', item.url);
    }
}

function setPublic(item: Presentation, value: boolean): void {
    saving.value = item.slug;
    router.patch(
        `/library/presentations/${item.slug}`,
        { public: value },
        {
            preserveScroll: true,
            onFinish: () => (saving.value = null),
        },
    );
}

function formatDate(iso: string): string {
    return new Date(iso).toLocaleDateString(undefined, {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
    });
}

function formatSize(bytes: number): string {
    return bytes < 1024 ? `${bytes} B` : `${Math.round(bytes / 1024)} KB`;
}
</script>

<template>
    <Head title="Presentations" />

    <div class="flex flex-1 flex-col gap-6 p-4">
        <Heading
            title="Presentations"
            description="Documentation pages served at /docs/{name}. Public pages open without signing in; private pages need a login."
        />

        <p
            v-if="presentations.length === 0"
            class="text-sm text-muted-foreground"
        >
            No presentations yet. Add an HTML file to resources/presentations
            and list it in config/presentations.php.
        </p>

        <ul class="flex flex-col gap-4">
            <li
                v-for="item in presentations"
                :key="item.slug"
                class="flex flex-col gap-4 rounded-xl border border-sidebar-border/70 p-5 md:flex-row md:items-start md:justify-between dark:border-sidebar-border"
            >
                <div class="min-w-0 space-y-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <h3 class="text-base font-semibold">
                            {{ item.title }}
                        </h3>
                        <Badge v-if="item.ticket" variant="outline">
                            {{ item.ticket }}
                        </Badge>
                        <Badge v-if="item.public" variant="default">
                            <Globe /> Public
                        </Badge>
                        <Badge v-else variant="secondary">
                            <Lock /> Sign-in required
                        </Badge>
                    </div>
                    <p
                        v-if="item.summary"
                        class="max-w-prose text-sm text-muted-foreground"
                    >
                        {{ item.summary }}
                    </p>
                    <p class="font-mono text-xs break-all">{{ item.url }}</p>
                    <ul v-if="item.pages.length" class="space-y-1 text-sm">
                        <li
                            v-for="sub in item.pages"
                            :key="sub.page"
                            class="flex flex-wrap items-center gap-x-3 gap-y-1"
                        >
                            <a
                                :href="sub.url"
                                target="_blank"
                                rel="noopener"
                                class="font-medium underline underline-offset-4"
                                >{{ sub.title }}</a
                            >
                            <a
                                v-if="sub.pdf"
                                :href="sub.pdf"
                                download
                                class="text-xs text-muted-foreground underline underline-offset-4"
                                >PDF</a
                            >
                        </li>
                    </ul>
                    <p class="text-xs text-muted-foreground">
                        Updated {{ formatDate(item.updated) }} ·
                        {{ formatSize(item.size) }}
                    </p>
                </div>

                <div class="flex shrink-0 flex-wrap gap-2">
                    <Button as-child variant="outline" size="sm">
                        <a :href="item.url" target="_blank" rel="noopener">
                            <ExternalLink /> Open
                        </a>
                    </Button>
                    <Button
                        v-if="item.pdf"
                        as-child
                        variant="outline"
                        size="sm"
                    >
                        <a :href="item.pdf" download> <Download /> PDF </a>
                    </Button>
                    <Button
                        v-if="item.slides"
                        as-child
                        variant="outline"
                        size="sm"
                    >
                        <a :href="item.slides" download>
                            <Download /> PowerPoint
                        </a>
                    </Button>
                    <Button variant="outline" size="sm" @click="copyLink(item)">
                        <Check v-if="copied === item.slug" />
                        <Copy v-else />
                        {{ copied === item.slug ? 'Copied' : 'Copy link' }}
                    </Button>
                    <Button
                        size="sm"
                        :variant="item.public ? 'secondary' : 'default'"
                        :disabled="saving === item.slug"
                        @click="setPublic(item, !item.public)"
                    >
                        <Lock v-if="item.public" />
                        <Globe v-else />
                        {{ item.public ? 'Make private' : 'Make public' }}
                    </Button>
                </div>
            </li>
        </ul>
    </div>
</template>
