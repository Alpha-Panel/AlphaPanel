<template>
    <Head :title="`${t('Django')} - ${domain.fqdn}`" />
    <ThemeProvider>
        <SidebarProvider>
            <AdminLayout>
                <PageBreadcrumb
                    :pageTitle="t('Django')"
                    :items="breadcrumbs"
                    :backHref="route('domains.show', domain.id)"
                />
                <Toast />

                <div class="min-w-0 rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-white/3 md:p-6">
                    <div class="mb-5 flex items-center">
                        <h3 class="text-lg font-semibold text-gray-800 dark:text-white/90">
                            <i class="fa-brands fa-python mr-2 text-success-500"></i>
                            {{ t('Django') }}
                        </h3>
                        <span class="ml-3 text-sm text-gray-500 dark:text-gray-400">{{ domain.fqdn }}</span>
                        <span class="ml-auto rounded-full px-3 py-1 text-xs font-medium" :class="statusClass">{{ processStatus }}</span>
                    </div>

                    <div v-if="!has_ftp_user" class="mb-5 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-300">
                        {{ t('This domain has no FTP user, which is required to run Django as an isolated user.') }}
                    </div>

                    <p class="mb-5 text-sm text-gray-500 dark:text-gray-400">
                        {{ t('Runs your Django project with gunicorn inside the php-code-server container. Caddy reverse-proxies to it over a unix socket and serves static and media files directly. Paths are relative to the domain directory.') }}
                    </p>

                    <form @submit.prevent="save" class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <label class="md:col-span-2 flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <input type="checkbox" v-model="form.enabled" class="h-4 w-4 rounded" />
                            {{ t('Enable Django for this domain') }}
                        </label>

                        <div>
                            <label class="field-label">{{ t('Server type') }}</label>
                            <select v-model="form.server_type" class="field">
                                <option value="wsgi">WSGI (gunicorn)</option>
                                <option value="asgi">ASGI (gunicorn + uvicorn worker)</option>
                            </select>
                        </div>
                        <div>
                            <label class="field-label">{{ t('Application module') }}</label>
                            <input v-model="form.app_module" class="field" placeholder="mysite.wsgi:application" />
                        </div>
                        <div>
                            <label class="field-label">{{ t('Project directory') }}</label>
                            <input v-model="form.project_dir" class="field" placeholder="httpdocs" />
                        </div>
                        <div>
                            <label class="field-label">{{ t('Virtualenv directory') }}</label>
                            <input v-model="form.venv_dir" class="field" placeholder="venv" />
                        </div>
                        <div>
                            <label class="field-label">{{ t('Workers') }}</label>
                            <input v-model.number="form.workers" type="number" min="1" max="16" class="field" />
                        </div>
                        <div>
                            <label class="field-label">{{ t('Timeout (seconds)') }}</label>
                            <input v-model.number="form.timeout" type="number" min="5" max="600" class="field" />
                        </div>
                        <div>
                            <label class="field-label">{{ t('Static URL') }}</label>
                            <input v-model="form.static_url" class="field" placeholder="/static/" />
                        </div>
                        <div>
                            <label class="field-label">{{ t('Static directory (STATIC_ROOT)') }}</label>
                            <input v-model="form.static_dir" class="field" placeholder="httpdocs/staticfiles" />
                        </div>
                        <div>
                            <label class="field-label">{{ t('Media URL') }}</label>
                            <input v-model="form.media_url" class="field" placeholder="/media/" />
                        </div>
                        <div>
                            <label class="field-label">{{ t('Media directory (MEDIA_ROOT)') }}</label>
                            <input v-model="form.media_dir" class="field" placeholder="httpdocs/media" />
                        </div>

                        <div class="md:col-span-2 flex flex-wrap gap-2">
                            <button type="submit" :disabled="busy" class="btn-primary">
                                <i v-if="busy" class="bx bx-loader-alt animate-spin"></i>
                                {{ t('Save') }}
                            </button>
                            <button type="button" :disabled="busy" class="btn-secondary" @click="restart">
                                <i class="bx bx-refresh"></i> {{ t('Restart') }}
                            </button>
                            <button type="button" :disabled="busy" class="btn-secondary" @click="loadLogs">
                                <i class="bx bx-file"></i> {{ t('Show log') }}
                            </button>
                        </div>
                    </form>

                    <h4 class="mt-8 mb-3 text-sm font-semibold text-gray-800 dark:text-white/90">{{ t('Management commands') }}</h4>
                    <div class="flex flex-wrap gap-2">
                        <button v-for="a in actions" :key="a" type="button" :disabled="busy" class="btn-secondary" @click="runAction(a)">
                            {{ actionLabels[a] ?? a }}
                        </button>
                    </div>

                    <pre v-if="output !== null" class="mt-4 max-h-96 overflow-auto rounded-lg bg-gray-900 p-4 text-xs text-gray-100">{{ output || t('(no output)') }}</pre>
                </div>
            </AdminLayout>
        </SidebarProvider>
    </ThemeProvider>
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import axios from 'axios';
import ThemeProvider from '@/Components/Layout/ThemeProvider.vue';
import SidebarProvider from '@/Components/Layout/SidebarProvider.vue';
import AdminLayout from '@/Components/Layout/AdminLayout.vue';
import PageBreadcrumb from '@/Components/Common/PageBreadcrumb.vue';
import Toast from '@/Components/UI/Toast.vue';
import { useToast } from '@/Composables/useToast';
import { useI18n } from '@/Composables/useI18n';

const props = defineProps<{
    domain: { id: number; fqdn: string };
    app: {
        enabled: boolean;
        server_type: string;
        app_module: string;
        workers: number;
        timeout: number;
        project_dir: string;
        venv_dir: string;
        static_url: string;
        static_dir: string | null;
        media_url: string;
        media_dir: string | null;
    };
    status: string;
    has_ftp_user: boolean;
    actions: string[];
}>();

const { t } = useI18n();
const { addToast } = useToast();

const form = reactive({ ...props.app });
const processStatus = ref(props.status);
const busy = ref(false);
const output = ref<string | null>(null);

const actionLabels: Record<string, string> = {
    setup_venv: t('Create virtualenv + gunicorn'),
    install_requirements: t('pip install -r requirements.txt'),
    collectstatic: 'collectstatic',
    migrate: 'migrate',
    check: 'check',
};

const breadcrumbs = computed(() => [
    { label: t('Domains'), href: route('domains.index') },
    { label: props.domain.fqdn, href: route('domains.show', props.domain.id) },
    { label: t('Django') },
]);

const statusClass = computed(() => {
    switch (processStatus.value) {
        case 'RUNNING': return 'bg-success-500/10 text-success-700 dark:text-success-300';
        case 'FATAL':
        case 'BACKOFF': return 'bg-error-500/10 text-error-700 dark:text-error-300';
        default: return 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300';
    }
});

const errorMessage = (e: any): string =>
    e?.response?.data?.message
    ?? Object.values(e?.response?.data?.errors ?? {}).flat().join(' ')
    ?? t('Operation failed.');

const call = async (fn: () => Promise<void>): Promise<void> => {
    if (busy.value) return;
    busy.value = true;
    try {
        await fn();
    } catch (e: any) {
        if (e?.response?.data?.output !== undefined) output.value = e.response.data.output;
        addToast('error', errorMessage(e) || t('Operation failed.'));
    } finally {
        busy.value = false;
    }
};

const save = () => call(async () => {
    const r = await axios.post(route('domains.django.update', props.domain.id), form);
    processStatus.value = r.data.process_status ?? processStatus.value;
    addToast('success', r.data.message);
});

const restart = () => call(async () => {
    const r = await axios.post(route('domains.django.restart', props.domain.id));
    addToast('success', r.data.message);
});

const loadLogs = () => call(async () => {
    const r = await axios.get(route('domains.django.logs', props.domain.id));
    output.value = r.data.output;
});

const runAction = (action: string) => call(async () => {
    const r = await axios.post(route('domains.django.action', props.domain.id), { action });
    output.value = r.data.output;
    addToast('success', r.data.message);
});
</script>

<style scoped>
@reference "../../../css/app.css";

.field-label { @apply mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400; }
.field { @apply h-10 w-full rounded-lg border border-gray-300 bg-transparent px-3 text-sm text-gray-800 dark:border-gray-700 dark:text-white/90; }
.btn-primary { @apply inline-flex h-9 items-center gap-2 rounded-lg bg-brand-500 px-4 text-sm font-medium text-white hover:bg-brand-600 disabled:opacity-60; }
.btn-secondary { @apply inline-flex h-9 items-center gap-2 rounded-lg border border-gray-300 px-3 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-60 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5; }
</style>
