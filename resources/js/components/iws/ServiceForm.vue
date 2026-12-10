<script setup lang="ts">
import { Save, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ApiError, useIwsApi } from '@/composables/useIwsApi';
import type { IwsService, UrlStyle } from '@/types/iws';

const props = defineProps<{ service: IwsService | null }>();
const emit = defineEmits<{
    saved: [service: IwsService];
    deleted: [id: number];
    cancel: [];
}>();

const api = useIwsApi();

const blank = () => ({
    in_svc_name: 'CM-',
    description: '',
    web_service_class: 'REST' as 'REST' | 'SOAP',
    url_style: 'rest_v2' as UrlStyle,
    owner_uri: 'cm',
    resource_category_uri: '',
    uri_component: '',
    custom_path: '',
    notes: '',
});

const form = ref(blank());
const errors = ref<Record<string, string[]>>({});
const saving = ref(false);

watch(
    () => props.service,
    (s) => {
        errors.value = {};
        form.value = s
            ? {
                  in_svc_name: s.in_svc_name,
                  description: s.description ?? '',
                  web_service_class: s.web_service_class,
                  url_style: s.url_style,
                  owner_uri: s.owner_uri ?? '',
                  resource_category_uri: s.resource_category_uri ?? '',
                  uri_component: s.uri_component ?? '',
                  custom_path: s.custom_path ?? '',
                  notes: s.notes ?? '',
              }
            : blank();
    },
    { immediate: true },
);

const previewPath = computed(() => {
    const f = form.value;
    const parts = {
        rest_v2: [
            'rest/apis',
            f.owner_uri,
            f.resource_category_uri,
            f.uri_component,
        ],
        rest_v1: ['rest/ouaf/api/iws', f.in_svc_name],
        soap: ['webservices', f.in_svc_name],
        custom: [f.custom_path],
    }[f.url_style];

    return (
        '{{baseUrl}}/' +
        parts
            .map((p) => (p ?? '').replace(/^\/+|\/+$/g, ''))
            .filter(Boolean)
            .join('/')
    );
});

async function save() {
    saving.value = true;
    errors.value = {};

    try {
        emit(
            'saved',
            await api.saveService(props.service?.id ?? null, form.value),
        );
    } catch (e) {
        if (e instanceof ApiError) {
            errors.value = e.errors;
        }
    } finally {
        saving.value = false;
    }
}

async function remove() {
    if (
        !props.service ||
        !confirm(`Delete ${props.service.in_svc_name} and all its test cases?`)
    ) {
        return;
    }

    await api.deleteService(props.service.id);
    emit('deleted', props.service.id);
}

const selectClass =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs dark:bg-input/30';
</script>

<template>
    <form class="space-y-4" @submit.prevent="save">
        <div class="grid gap-4 sm:grid-cols-2">
            <div class="space-y-1.5">
                <Label for="svc-name">IWS name (IN_SVC_NAME)</Label>
                <Input
                    id="svc-name"
                    v-model="form.in_svc_name"
                    class="font-mono"
                />
                <p v-if="errors.in_svc_name" class="text-xs text-destructive">
                    {{ errors.in_svc_name[0] }}
                </p>
            </div>
            <div class="space-y-1.5">
                <Label for="svc-desc">Description</Label>
                <Input id="svc-desc" v-model="form.description" />
            </div>
            <div class="space-y-1.5">
                <Label for="svc-class">Web service class</Label>
                <select
                    id="svc-class"
                    v-model="form.web_service_class"
                    :class="selectClass"
                >
                    <option value="REST">REST</option>
                    <option value="SOAP">SOAP</option>
                </select>
            </div>
            <div class="space-y-1.5">
                <Label for="svc-style">URL style</Label>
                <select
                    id="svc-style"
                    v-model="form.url_style"
                    :class="selectClass"
                >
                    <option value="rest_v2">
                        REST 2.0: /rest/apis/owner/category/uri
                    </option>
                    <option value="rest_v1">
                        REST 1.0: /rest/ouaf/api/iws/NAME
                    </option>
                    <option value="soap">SOAP: /webservices/NAME</option>
                    <option value="custom">Custom path</option>
                </select>
            </div>
            <template v-if="form.url_style === 'rest_v2'">
                <div class="space-y-1.5">
                    <Label for="svc-owner">Owner URI component</Label>
                    <Input
                        id="svc-owner"
                        v-model="form.owner_uri"
                        class="font-mono"
                        placeholder="cm"
                    />
                </div>
                <div class="space-y-1.5">
                    <Label for="svc-cat">Resource category URI</Label>
                    <Input
                        id="svc-cat"
                        v-model="form.resource_category_uri"
                        class="font-mono"
                        placeholder="customer"
                    />
                </div>
                <div class="space-y-1.5 sm:col-span-2">
                    <Label for="svc-uri"
                        >IWS URI component (F1_IWS_SVC.URI_COMPONENT)</Label
                    >
                    <Input
                        id="svc-uri"
                        v-model="form.uri_component"
                        class="font-mono"
                        placeholder="myAccounts"
                    />
                </div>
            </template>
            <div
                v-if="form.url_style === 'custom'"
                class="space-y-1.5 sm:col-span-2"
            >
                <Label for="svc-custom">Path after base URL</Label>
                <Input
                    id="svc-custom"
                    v-model="form.custom_path"
                    class="font-mono"
                    placeholder="/soap/api/iws/CM-MyAccounts"
                />
                <p v-if="errors.custom_path" class="text-xs text-destructive">
                    {{ errors.custom_path[0] }}
                </p>
            </div>
        </div>

        <div class="rounded-md bg-muted px-3 py-2 font-mono text-xs break-all">
            {{ previewPath }}
        </div>

        <div class="space-y-1.5">
            <Label for="svc-notes">Notes</Label>
            <textarea
                id="svc-notes"
                v-model="form.notes"
                rows="4"
                class="w-full rounded-md border border-input bg-transparent px-3 py-2 font-mono text-xs shadow-xs dark:bg-input/30"
            />
        </div>

        <div class="flex gap-2">
            <Button type="submit" :disabled="saving"
                ><Save />
                {{ service ? 'Save service' : 'Create service' }}</Button
            >
            <Button type="button" variant="outline" @click="emit('cancel')"
                >Close</Button
            >
            <Button
                v-if="service"
                type="button"
                variant="ghost"
                class="ml-auto text-destructive"
                @click="remove"
            >
                <Trash2 /> Delete service
            </Button>
        </div>
    </form>
</template>
