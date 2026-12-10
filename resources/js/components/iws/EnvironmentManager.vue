<script setup lang="ts">
import { Download, Plus, Save, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import KeyValueEditor from '@/components/iws/KeyValueEditor.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ApiError, useIwsApi } from '@/composables/useIwsApi';
import type { IwsEnvironment, KeyValue } from '@/types/iws';

const props = defineProps<{ environments: IwsEnvironment[] }>();
const emit = defineEmits<{
    saved: [env: IwsEnvironment];
    deleted: [id: number];
}>();

const api = useIwsApi();
const VAR_TOKEN = '{' + '{name}' + '}';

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
    variables: KeyValue | null;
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
    variables: { personId: '', accountId: '' },
    default_headers: {},
    notes: '',
    is_default: false,
    is_production: false,
});

const selectedId = ref<number | null>(props.environments[0]?.id ?? null);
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
              variables: { ...(env.variables ?? {}) },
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
        const { id, ...rest } = form.value;
        const payload = { ...rest, has_password: undefined };
        const env = await api.saveEnvironment(id, payload);
        emit('saved', env);
        selectedId.value = env.id;
        load(env);
        message.value = 'Saved.';
    } catch (e) {
        if (e instanceof ApiError) {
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
            `Delete environment ${form.value.name}? Its run history is kept.`,
        )
    ) {
        return;
    }

    await api.deleteEnvironment(form.value.id);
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
                <span class="truncate">{{ env.name }}</span>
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
                    >Variables
                    <span class="font-normal text-muted-foreground"
                        >used as {{ VAR_TOKEN }}</span
                    ></Label
                >
                <KeyValueEditor
                    v-model="form.variables"
                    key-placeholder="personId"
                    value-placeholder="1234567890"
                />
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
                    v-if="!isNew"
                    as="a"
                    variant="outline"
                    :href="api.environmentUrl(form.id!)"
                >
                    <Download /> Postman environment
                </Button>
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
                and never included in Postman exports.
            </p>
        </form>
    </div>
</template>
