<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Check, ChevronDown, Server, Settings2 } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useEnvironments } from '@/composables/useEnvironments';

const { current, options, activate } = useEnvironments();

function choose(id: number) {
    if (id !== current.value?.id) {
        activate(id);
    }
}
</script>

<template>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <Button
                variant="outline"
                size="sm"
                class="h-8 max-w-[16rem] gap-2"
                :class="
                    current?.is_production
                        ? 'border-red-500/60 bg-red-50 text-red-700 hover:bg-red-100 dark:bg-red-950/40 dark:text-red-300'
                        : ''
                "
                :title="current ? current.base_url : 'No environment set up'"
                data-test="environment-switcher"
            >
                <span
                    class="size-2 shrink-0 rounded-full"
                    :class="
                        !current
                            ? 'bg-muted-foreground'
                            : current.is_production
                              ? 'animate-pulse bg-red-500'
                              : 'bg-emerald-500'
                    "
                />
                <span class="hidden text-xs text-muted-foreground sm:inline"
                    >Environment</span
                >
                <span class="truncate font-medium">{{
                    current?.name ?? 'None'
                }}</span>
                <span
                    v-if="current?.is_production"
                    class="rounded bg-red-600 px-1 text-[10px] font-semibold text-white"
                    >PROD</span
                >
                <ChevronDown class="size-3.5 opacity-60" />
            </Button>
        </DropdownMenuTrigger>

        <DropdownMenuContent align="end" class="w-72">
            <DropdownMenuLabel class="text-xs text-muted-foreground"
                >Working against</DropdownMenuLabel
            >
            <DropdownMenuItem
                v-for="env in options"
                :key="env.id"
                class="flex items-start gap-2"
                @select="choose(env.id)"
            >
                <Check
                    class="mt-0.5 size-4 shrink-0"
                    :class="env.id === current?.id ? '' : 'invisible'"
                />
                <div class="min-w-0 flex-1">
                    <div class="flex items-center gap-1.5">
                        <span class="truncate font-medium">{{ env.name }}</span>
                        <span
                            v-if="env.is_production"
                            class="rounded bg-red-600 px-1 text-[10px] font-semibold text-white"
                            >PROD</span
                        >
                        <span
                            v-else-if="env.is_default"
                            class="text-[10px] text-muted-foreground"
                            >default</span
                        >
                    </div>
                    <div
                        class="truncate font-mono text-[11px] text-muted-foreground"
                    >
                        {{ env.base_url }}
                    </div>
                </div>
            </DropdownMenuItem>
            <div
                v-if="!options.length"
                class="flex items-center gap-2 px-2 py-1.5 text-sm text-muted-foreground"
            >
                <Server class="size-4" /> No environments yet
            </div>
            <DropdownMenuSeparator />
            <DropdownMenuItem as-child>
                <Link href="/settings/environments" class="cursor-pointer">
                    <Settings2 class="size-4" /> Manage environments
                </Link>
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
