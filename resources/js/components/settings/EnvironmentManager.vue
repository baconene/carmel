<script setup lang="ts">
import { CircleCheck, Plus, Save, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import KeyValueEditor from '@/components/iws/KeyValueEditor.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    EnvironmentApiError,
    useEnvironments,
} from '@/composables/useEnvironments';
import type { IwsEnvironment, KeyValue } from '@/types/iws';

const props = defineProps<{
    environments: IwsEnvironment[];
    currentId: number | null;
}>();
const emit = defineEmits<{
    saved: [env: IwsEnvironment];
    deleted: [id: number];
    activate: [id: number];
}>();

const api = useEnvironments();

type Form = {
    id: number | null;
    name: string;
    base_url: string;
    username: string;
    password: string;
    clear_password: boolean;
    has_password: boolean;
    verify_ssl: boolean;
    timeout_seconds: number;
    default_headers: KeyValue | null;
    notes: string;
    is_default: boolean;
    is_production: boolean;
};

const blank = (): Form => ({
    id: null,
    name: '',
    base_url: 'https://',
    username: '',
    password: '',
    clear_password: false,
    has_password: false,
    verify_ssl: true,
    timeout_seconds: 60,
    default_headers: {},
    notes: '',
    is_default: false,
    is_production: false,
});

const selectedId = ref<number | null>(
    props.currentId ?? props.environments[0]?.id ?? null,
);
const form = ref<Form>(blank());
const errors = ref<Record<string, string[]>>({});
const saving = ref(false);
const message = ref('');

function load(env: IwsEnvironment | undefined) {
    errors.value = {};
    message.value = '';
    form.value = env
        ? {
              id: env.id,
              name: env.name,
              base_url: env.base_url,
              username: env.username ?? '',
              password: '',
              clear_password: false,
              has_password: env.has_password,
              verify_ssl: env.verify_ssl,
              timeout_seconds: env.timeout_seconds,
              default_headers: { ...(env.default_headers ?? {}) },
              notes: env.notes ?? '',
              is_default: env.is_default,
              is_production: env.is_production,
          }
        : blank();
}

watch(selectedId, (id) => load(props.environments.find((e) => e.id === id)), {
    immediate: true,
});

const isNew = computed(() => form.value.id === null);

async function save() {
    saving.value = true;
    errors.value = {};

    try {
        // eslint-disable-next-line @typescript-eslint/no-unused-vars
        const { id, has_password, ...payload } = form.value;
        const env = await api.save(id, {
            ...payload,
            username: payload.username || null,
            notes: payload.notes || null,
        });
        emit('saved', env);
        selectedId.value = env.id;
        load(env);
        message.value = 'Saved.';
    } catch (e) {
        if (e instanceof EnvironmentApiError) {
            errors.value = e.errors;
            message.value = e.message;
        }
    } finally {
        saving.value = false;
    }
}

async function remove() {
    if (
        !form.value.id ||
        !confirm(
            `Delete environment ${form.value.name}? Its IWS run history is kept.`,
        )
    ) {
        return;
    }

    await api.remove(form.value.id);
    emit('deleted', form.value.id);
    selectedId.value =
        props.environments.find((e) => e.id !== form.value.id)?.id ?? null;
}

function startNew() {
    selectedId.value = null;
    load(undefined);
}
</script>

<template>
    <div class="grid gap-6 md:grid-cols-[220px_1fr]">
        <div class="space-y-2">
            <button
                v-for="env in environments"
                :key="env.id"
                type="button"
                class="flex w-full items-center justify-between rounded-md px-3 py-2 text-left text-sm hover:bg-accent"
                :class="{ 'bg-accent font-medium': env.id === selectedId }"
                @click="selectedId = env.id"
            >
                <span class="flex min-w-0 items-center gap-1.5">
                    <span
                        class="size-2 shrink-0 rounded-full"
                        :class="
                            env.id === currentId
                                ? env.is_production
                                    ? 'bg-red-500'
                                    : 'bg-emerald-500'
                                : 'bg-transparent'
                        "
                        :title="env.id === currentId ? 'In use' : undefined"
                    />
                    <span class="truncate">{{ env.name }}</span>
                </span>
                <Badge v-if="env.is_production" variant="destructive"
                    >PROD</Badge
                >
                <Badge v-else-if="env.is_default" variant="secondary"
                    >default</Badge
                >
            </button>
            <Button variant="outline" size="sm" class="w-full" @click="startNew"
                ><Plus /> New environment</Button
            >
        </div>

        <form class="space-y-5" @submit.prevent="save">
            <div class="grid gap-4 sm:grid-cols-2">
                <div class="space-y-1.5">
                    <Label for="env-name">Name</Label>
                    <Input
                        id="env-name"
                        v-model="form.name"
                        placeholder="CARMEL-DEV"
                    />
                    <p v-if="errors.name" class="text-xs text-destructive">
                        {{ errors.name[0] }}
                    </p>
                </div>
                <div class="space-y-1.5">
                    <Label for="env-url"
                        >Base URL (through the context root)</Label
                    >
                    <Input
                        id="env-url"
                        v-model="form.base_url"
                        placeholder="https://host:port/ouaf"
                        class="font-mono"
                    />
                    <p v-if="errors.base_url" class="text-xs text-destructive">
                        {{ errors.base_url[0] }}
                    </p>
                </div>
                <div class="space-y-1.5">
                    <Label for="env-user">OUAF user (basic auth)</Label>
                    <Input
                        id="env-user"
                        v-model="form.username"
                        autocomplete="off"
                        placeholder="SYSUSER"
                    />
                </div>
                <div class="space-y-1.5">
                    <Label for="env-pass">Password</Label>
                    <Input
                        id="env-pass"
                        v-model="form.password"
                        type="password"
                        autocomplete="new-password"
                        :placeholder="
                            form.has_password
                                ? 'Saved (leave blank to keep)'
                                : 'Not set'
                        "
                    />
                    <label
                        v-if="form.has_password"
                        class="flex items-center gap-2 text-xs text-muted-foreground"
                    >
                        <input v-model="form.clear_password" type="checkbox" />
                        Remove saved password
                    </label>
                </div>
                <div class="space-y-1.5">
                    <Label for="env-timeout">Timeout (seconds)</Label>
                    <Input
                        id="env-timeout"
                        v-model.number="form.timeout_seconds"
                        type="number"
                        min="1"
                        max="600"
                    />
                </div>
                <div class="flex flex-col justify-end gap-2 pb-1 text-sm">
                    <label class="flex items-center gap-2">
                        <input v-model="form.verify_ssl" type="checkbox" />
                        Verify SSL certificate
                    </label>
                    <label class="flex items-center gap-2">
                        <input v-model="form.is_default" type="checkbox" />
                        Default environment
                    </label>
                    <label class="flex items-center gap-2">
                        <input v-model="form.is_production" type="checkbox" />
                        Production (confirm before requests that write data)
                    </label>
                </div>
            </div>

            <div class="space-y-1.5">
                <Label
                    >Default headers
                    <span class="font-normal text-muted-foreground"
                        >sent on every request</span
                    ></Label
                >
                <KeyValueEditor
                    v-model="form.default_headers"
                    key-placeholder="Header"
                    value-placeholder="Value"
                />
            </div>

            <div class="space-y-1.5">
                <Label for="env-notes">Notes</Label>
                <textarea
                    id="env-notes"
                    v-model="form.notes"
                    rows="3"
                    class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs dark:bg-input/30"
                />
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <Button type="submit" :disabled="saving"
                    ><Save /> {{ isNew ? 'Create' : 'Save' }}</Button
                >
                <Button
                    v-if="!isNew && form.id !== currentId"
                    type="button"
                    variant="outline"
                    @click="emit('activate', form.id!)"
                >
                    <CircleCheck /> Use this environment
                </Button>
                <span
                    v-else-if="!isNew"
                    class="inline-flex items-center gap-1 text-sm text-emerald-600"
                    ><CircleCheck class="size-4" /> In use</span
                >
                <Button
                    v-if="!isNew"
                    type="button"
                    variant="ghost"
                    class="text-destructive"
                    @click="remove"
                >
                    <Trash2 /> Delete
                </Button>
                <span class="text-sm text-muted-foreground">{{ message }}</span>
            </div>
            <p class="text-xs text-muted-foreground">
                Passwords are stored encrypted, never sent back to the browser,
                and never included in Postman exports. Request variables
                (personId, accountId, …) are edited per environment in the IWS
                API Tester.
            </p>
        </form>
    </div>
</template>
