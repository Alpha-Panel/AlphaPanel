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
                    <div class="mb-5 flex flex-wrap items-center gap-2">
                        <h3 class="text-lg font-semibold text-gray-800 dark:text-white/90">
                            <i class="fa-brands fa-python mr-2 text-success-500"></i>
                            {{ t('Django') }}
                        </h3>
                        <span class="ml-1 text-sm text-gray-500 dark:text-gray-400">{{ domain.fqdn }}</span>
                        <span class="ml-auto rounded-full px-3 py-1 text-xs font-medium" :class="statusClass">{{ processStatus }}</span>
                        <button type="button" :disabled="busy" :class="btnSecondary" @click="refreshStatus">
                            <i class="bx bx-refresh"></i> {{ t('Refresh status') }}
                        </button>
                    </div>

                    <div v-if="!has_ftp_user" class="mb-5 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-300">
                        {{ t('This domain has no FTP user, which is required to run Django as an isolated user.') }}
                    </div>

                    <div v-if="processStatus === 'VENV_MISSING'" class="mb-5 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-300">
                        {{ t('The virtualenv does not exist yet. Run Deploy first.') }}
                    </div>

                    <div v-if="info.python || info.gunicorn || info.health !== null" class="mb-5 flex flex-wrap gap-x-6 gap-y-1 rounded-lg border border-gray-200 p-3 text-sm text-gray-600 dark:border-gray-800 dark:text-gray-300">
                        <span v-if="info.python">Python <b>{{ info.python }}</b></span>
                        <span v-if="info.gunicorn">gunicorn <b>{{ info.gunicorn }}</b></span>
                        <span v-if="info.health !== null">
                            {{ t('Health') }} <code>{{ form.health_path }}</code>
                            <b :class="info.health >= 200 && info.health < 400 ? 'text-success-600' : 'text-error-600'">HTTP {{ info.health }}</b>
                        </span>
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
                            <label :class="labelCls">{{ t('Server type') }}</label>
                            <select v-model="form.server_type" :class="fieldCls">
                                <option value="wsgi">WSGI (gunicorn)</option>
                                <option value="asgi">ASGI (gunicorn + uvicorn worker)</option>
                            </select>
                        </div>
                        <div>
                            <label :class="labelCls">{{ t('Application module') }}</label>
                            <input v-model="form.app_module" :class="fieldCls" placeholder="config.wsgi:application" />
                        </div>
                        <div>
                            <label :class="labelCls">{{ t('Python version') }}</label>
                            <select v-model="form.python_version" :class="fieldCls">
                                <option v-for="v in python_versions" :key="v" :value="v">{{ v === 'system' ? t('System (Debian python3)') : v === 'latest' ? t('Latest stable (newest available)') : v }}</option>
                            </select>
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ t('Changing the version recreates the virtualenv on the next Deploy.') }}</p>
                        </div>
                        <div>
                            <label :class="labelCls">{{ t('Package manager') }}</label>
                            <select v-model="form.package_manager" :class="fieldCls">
                                <option value="auto">{{ t('Auto (uv.lock / requirements.txt / pyproject.toml)') }}</option>
                                <option value="pip">pip</option>
                                <option value="uv">uv</option>
                            </select>
                        </div>
                        <div>
                            <label :class="labelCls">{{ t('Settings module') }}</label>
                            <input v-model="form.settings_module" :class="fieldCls" placeholder="myproject.settings.prod" />
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ t('Sets DJANGO_SETTINGS_MODULE for gunicorn and the management commands.') }}</p>
                        </div>
                        <div>
                            <label :class="labelCls">{{ t('Health check path') }}</label>
                            <input v-model="form.health_path" :class="fieldCls" placeholder="/api/health" />
                        </div>
                        <div>
                            <label :class="labelCls">{{ t('Project directory') }}</label>
                            <input v-model="form.project_dir" :class="fieldCls" placeholder="httpdocs" />
                        </div>
                        <div>
                            <label :class="labelCls">{{ t('Virtualenv directory') }}</label>
                            <input v-model="form.venv_dir" :class="fieldCls" placeholder="venv" />
                        </div>
                        <div>
                            <label :class="labelCls">{{ t('Workers') }}</label>
                            <input v-model.number="form.workers" type="number" min="1" max="16" :class="fieldCls" />
                        </div>
                        <div>
                            <label :class="labelCls">{{ t('Timeout (seconds)') }}</label>
                            <input v-model.number="form.timeout" type="number" min="5" max="600" :class="fieldCls" />
                        </div>
                        <div>
                            <label :class="labelCls">{{ t('Max requests per worker') }}</label>
                            <input v-model.number="form.max_requests" type="number" min="1" :class="fieldCls" :placeholder="t('Unlimited')" />
                        </div>
                        <div></div>
                        <div>
                            <label :class="labelCls">{{ t('Static URL') }}</label>
                            <input v-model="form.static_url" :class="fieldCls" placeholder="/static/" />
                        </div>
                        <div>
                            <label :class="labelCls">{{ t('Static directory (STATIC_ROOT)') }}</label>
                            <input v-model="form.static_dir" :class="fieldCls" placeholder="httpdocs/staticfiles" />
                        </div>
                        <div>
                            <label :class="labelCls">{{ t('Media URL') }}</label>
                            <input v-model="form.media_url" :class="fieldCls" placeholder="/media/" />
                        </div>
                        <div>
                            <label :class="labelCls">{{ t('Media directory (MEDIA_ROOT)') }}</label>
                            <input v-model="form.media_dir" :class="fieldCls" placeholder="httpdocs/media" />
                        </div>

                        <label class="md:col-span-2 flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <input type="checkbox" v-model="form.allow_migrate" class="h-4 w-4 rounded" />
                            {{ t('Allow running migrate from the panel') }}
                        </label>

                        <div class="md:col-span-2">
                            <div class="mb-1 flex items-center">
                                <label :class="labelCls" class="mb-0">{{ t('Environment variables') }}</label>
                                <button type="button" class="ml-3 text-xs text-brand-500 hover:underline" @click="showEnv = !showEnv">
                                    {{ showEnv ? t('Hide values') : t('Show values') }}
                                </button>
                                <button type="button" class="ml-auto text-xs text-brand-500 hover:underline" @click="addEnv">+ {{ t('Add variable') }}</button>
                            </div>
                            <p v-if="!form.env.length" class="text-xs text-gray-500 dark:text-gray-400">{{ t('No variables set. Values are stored encrypted.') }}</p>
                            <div v-for="(row, i) in form.env" :key="i" class="mb-2 grid grid-cols-12 gap-2">
                                <input v-model="row.key" :class="fieldCls" class="col-span-4 font-mono" placeholder="SECRET_KEY" autocomplete="off" />
                                <input v-model="row.value" :type="showEnv ? 'text' : 'password'" :class="fieldCls" class="col-span-7 font-mono" autocomplete="new-password" />
                                <button type="button" class="col-span-1 text-sm text-error-600 hover:underline" @click="form.env.splice(i, 1)">{{ t('Remove') }}</button>
                            </div>
                        </div>

                        <div class="md:col-span-2 flex flex-wrap gap-2">
                            <button type="submit" :disabled="busy" :class="btnPrimary">
                                <i v-if="busy" class="bx bx-loader-alt animate-spin"></i>
                                {{ t('Save') }}
                            </button>
                            <button type="button" :disabled="busy" :class="btnSecondary" @click="restart">
                                <i class="bx bx-refresh"></i> {{ t('Restart') }}
                            </button>
                            <button type="button" :disabled="busy" :class="btnSecondary" @click="loadLogs">
                                <i class="bx bx-file"></i> {{ t('Show log') }}
                            </button>
                        </div>
                    </form>

                    <h4 class="mt-8 mb-3 text-sm font-semibold text-gray-800 dark:text-white/90">{{ t('Deploy') }}</h4>
                    <p class="mb-3 text-xs text-gray-500 dark:text-gray-400">{{ t('Save the configuration first. Deploy creates or recreates the virtualenv when needed, installs dependencies, runs collectstatic and check --deploy, then restarts the process.') }}</p>
                    <div class="flex flex-wrap items-center gap-3">
                        <button type="button" :disabled="busy || !configured" :class="btnPrimary" @click="runAction('deploy')">
                            <i class="bx bx-rocket"></i> {{ t('Deploy') }}
                        </button>
                        <label v-if="form.allow_migrate" class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                            <input type="checkbox" v-model="deployMigrate" class="h-4 w-4 rounded" />
                            {{ t('Also run migrate') }}
                        </label>
                    </div>

                    <h4 class="mt-6 mb-3 text-sm font-semibold text-gray-800 dark:text-white/90">{{ t('Management commands') }}</h4>
                    <div class="flex flex-wrap gap-2">
                        <button v-for="a in singleActions" :key="a" type="button" :disabled="busy || !configured" :class="btnSecondary" @click="onAction(a)">
                            {{ actionLabels[a] ?? a }}
                        </button>
                    </div>

                    <pre v-if="output !== null" class="mt-4 max-h-96 overflow-auto rounded-lg bg-gray-900 p-4 text-xs text-gray-100">{{ output || t('(no output)') }}</pre>
                </div>

                <div v-if="confirmMigrate" class="fixed inset-0 z-99999 flex items-center justify-center bg-black/50 p-4">
                    <div class="w-full max-w-md rounded-2xl bg-white p-6 dark:bg-gray-900">
                        <h4 class="mb-2 text-base font-semibold text-gray-800 dark:text-white/90">{{ t('Run migrate?') }}</h4>
                        <p class="mb-5 text-sm text-gray-600 dark:text-gray-300">{{ t('This applies database migrations to the production database of this site. Review migrate --plan first.') }}</p>
                        <div class="flex justify-end gap-2">
                            <button type="button" :class="btnSecondary" @click="confirmMigrate = false">{{ t('Cancel') }}</button>
                            <button type="button" :class="btnPrimary" @click="confirmMigrate = false; runAction('migrate')">{{ t('Run migrate') }}</button>
                        </div>
                    </div>
                </div>
            </AdminLayout>
        </SidebarProvider>
    </ThemeProvider>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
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
        python_version: string;
        package_manager: string;
        settings_module: string | null;
        env: { key: string; value: string }[];
        allow_migrate: boolean;
        max_requests: number | null;
        health_path: string | null;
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
    configured: boolean;
    python_versions: string[];
    has_ftp_user: boolean;
    can_manage: boolean;
    actions: string[];
}>();

const { t } = useI18n();
const { addToast } = useToast();

// Plain Tailwind utility strings, so no component CSS block is needed.
const labelCls = 'mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400';
const fieldCls = 'h-10 w-full rounded-lg border border-gray-300 bg-transparent px-3 text-sm text-gray-800 dark:border-gray-700 dark:text-white/90';
const btnPrimary = 'inline-flex h-9 items-center gap-2 rounded-lg bg-brand-500 px-4 text-sm font-medium text-white hover:bg-brand-600 disabled:opacity-60';
const btnSecondary = 'inline-flex h-9 items-center gap-2 rounded-lg border border-gray-300 px-3 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-60 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5';

const form = reactive({ ...props.app, env: props.app.env.map((e) => ({ ...e })) });
const configured = ref(props.configured);
const processStatus = ref(props.configured ? '...' : 'NOT_CONFIGURED');
const info = reactive<{ python: string | null; gunicorn: string | null; health: number | null }>({ python: null, gunicorn: null, health: null });
const busy = ref(false);
const output = ref<string | null>(null);
const showEnv = ref(false);
const deployMigrate = ref(false);
const confirmMigrate = ref(false);

const singleActions = computed(() =>
    props.actions.filter((a) => a !== 'deploy' && (a !== 'migrate' || form.allow_migrate)),
);

const actionLabels: Record<string, string> = {
    setup_venv: t('Recreate virtualenv'),
    install_deps: t('Install dependencies'),
    collectstatic: 'collectstatic',
    check: 'check --deploy',
    migrate_plan: 'migrate --plan',
    migrate: 'migrate',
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
        case 'VENV_MISSING': return 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300';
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

const loadStatus = async (): Promise<void> => {
    if (!configured.value) return;
    try {
        const r = await axios.get(route('domains.django.status', props.domain.id));
        processStatus.value = r.data.status;
        info.python = r.data.python;
        info.gunicorn = r.data.gunicorn;
        info.health = r.data.health;
    } catch {
        processStatus.value = 'UNKNOWN';
    }
};

const refreshStatus = () => call(loadStatus);

const addEnv = () => form.env.push({ key: '', value: '' });

const save = () => call(async () => {
    const payload = { ...form, env: form.env.filter((e) => e.key.trim() !== '') };
    const r = await axios.post(route('domains.django.update', props.domain.id), payload);
    configured.value = true;
    addToast('success', r.data.message);
    await loadStatus();
});

const restart = () => call(async () => {
    const r = await axios.post(route('domains.django.restart', props.domain.id));
    addToast('success', r.data.message);
    await loadStatus();
});

const loadLogs = () => call(async () => {
    const r = await axios.get(route('domains.django.logs', props.domain.id));
    output.value = r.data.output;
});

const runAction = (action: string) => call(async () => {
    output.value = t('Running... this can take several minutes.');
    const r = await axios.post(
        route('domains.django.action', props.domain.id),
        { action, migrate: action === 'deploy' ? deployMigrate.value : undefined },
        { timeout: 0 },
    );
    output.value = r.data.output;
    addToast('success', r.data.message);
    await loadStatus();
});

// migrate (not --plan) always asks first.
const onAction = (action: string) => {
    if (action === 'migrate') {
        confirmMigrate.value = true;
        return;
    }
    runAction(action);
};

onMounted(loadStatus);
</script>
