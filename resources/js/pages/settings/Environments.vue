<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import Heading from '@/components/Heading.vue';
import EnvironmentManager from '@/components/settings/EnvironmentManager.vue';
import { useEnvironments } from '@/composables/useEnvironments';
import type { IwsEnvironment } from '@/types/iws';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Environment settings', href: '/settings/environments' },
        ],
    },
});

const props = defineProps<{
    environments: IwsEnvironment[];
    currentEnvironmentId: number | null;
}>();

const { current, activate, refreshShared } = useEnvironments();

const list = ref<IwsEnvironment[]>([...props.environments]);
watch(
    () => props.environments,
    (next) => (list.value = [...next]),
);

function onSaved(env: IwsEnvironment) {
    if (env.is_default) {
        list.value.forEach((e) => (e.is_default = false));
    }

    const i = list.value.findIndex((e) => e.id === env.id);

    if (i >= 0) {
        list.value[i] = env;
    } else {
        list.value.push(env);
    }

    refreshShared();
}

function onDeleted(id: number) {
    list.value = list.value.filter((e) => e.id !== id);
    refreshShared();
}
</script>

<template>
    <Head title="Environment settings" />

    <h1 class="sr-only">Environment settings</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            title="Environments"
            description="The Oracle CCS environments this application connects to. The one in use is shown in the header and used by every tool, including the IWS API Tester and IWS-driven screens."
        />

        <EnvironmentManager
            :environments="list"
            :current-id="current?.id ?? currentEnvironmentId"
            @saved="onSaved"
            @deleted="onDeleted"
            @activate="activate"
        />
    </div>
</template>
