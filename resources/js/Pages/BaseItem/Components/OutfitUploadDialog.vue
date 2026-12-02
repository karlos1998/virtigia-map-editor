<script setup lang="ts">
import axios from 'axios';
import Button from 'primevue/button';
import { computed, ref, useId } from 'vue';
import { route } from 'ziggy-js';

const emit = defineEmits<{
    uploaded: [outfit: { src: string; url: string }];
}>();

const maxBytes = 5 * 1024 * 1024;
const id = useId();
const dialog = ref<HTMLDialogElement>();
const file = ref<File>();
const directory = ref('');
const directories = ref<string[]>([]);
const newDirectory = ref('');
const selectedDirectory = ref('');
const action = ref<'list' | 'create' | 'upload'>();
const error = ref('');
const progress = ref<number>();
const directoryParts = computed(() => directory.value ? directory.value.split('/') : []);

function message(cause: unknown): string {
    if (axios.isAxiosError(cause)) {
        const response = cause.response?.data;
        if (cause.response?.status === 413) {
            return 'Serwer odrzucił plik ze względu na rozmiar.';
        }

        return Object.values(response?.errors ?? {}).flat().join(' ') || response?.message || 'Sprawdź połączenie i spróbuj ponownie.';
    }

    return 'Operacja nie powiodła się. Spróbuj ponownie.';
}

async function browse(path: string) {
    action.value = 'list';
    error.value = '';

    try {
        const { data } = await axios.get<{ directories: string[] }>(route('assets.outfits.directories.index'), {
            params: { directory: path },
        });
        directory.value = path;
        directories.value = data.directories;
    } catch (cause) {
        error.value = message(cause);
    } finally {
        selectedDirectory.value = '';
        action.value = undefined;
    }
}

function open() {
    dialog.value?.showModal();
    void browse('');
}

function reset() {
    file.value = undefined;
    directory.value = '';
    directories.value = [];
    newDirectory.value = '';
    error.value = '';
    const input = dialog.value?.querySelector<HTMLInputElement>('input[type=file]');
    if (input) {
        input.value = '';
    }
}

function selectFile(event: Event) {
    const input = event.target as HTMLInputElement;
    const selected = input.files?.[0];
    error.value = '';
    file.value = selected;
    if (selected && selected.size > maxBytes) {
        file.value = undefined;
        input.value = '';
        error.value = 'Plik stroju może mieć maksymalnie 5 MB.';
    }
}

async function createDirectory() {
    action.value = 'create';
    error.value = '';

    try {
        const { data } = await axios.post<{ directory: string }>(route('assets.outfits.directories.store'), {
            directory: directory.value,
            name: newDirectory.value.trim(),
        }, { headers: { Accept: 'application/json' } });
        newDirectory.value = '';
        directory.value = data.directory;
        directories.value = [];
        await browse(data.directory);
    } catch (cause) {
        error.value = message(cause);
    } finally {
        action.value = undefined;
    }
}

async function upload() {
    if (!file.value || action.value) {
        return;
    }

    const body = new FormData();
    body.append('file', file.value);
    body.append('directory', directory.value);
    action.value = 'upload';
    error.value = '';
    progress.value = undefined;

    try {
        const { data } = await axios.post<{ src: string; url: string }>(route('assets.outfits.upload'), body, {
            headers: { Accept: 'application/json' },
            onUploadProgress: ({ loaded, total }) => {
                if (total) {
                    progress.value = Math.min(100, Math.round(100 * loaded / total));
                }
            },
        });
        emit('uploaded', data);
        dialog.value?.close();
    } catch (cause) {
        error.value = message(cause);
    } finally {
        action.value = undefined;
    }
}

defineExpose({ open });
</script>

<template>
    <Teleport to="body">
        <dialog
            ref="dialog"
            :aria-labelledby="`${id}-title`"
            class="max-h-[calc(100%-2rem)] w-[min(34rem,calc(100%-2rem))] overflow-auto rounded-xl border border-surface-200 bg-surface-0 p-0 text-surface-900 shadow-xl dark:border-surface-700 dark:bg-surface-900 dark:text-surface-0"
            @close="reset"
            @cancel="action && $event.preventDefault()"
        >
            <form class="flex flex-col gap-5 p-5 sm:p-6" @submit.prevent="upload">
                <h1 :id="`${id}-title`" class="text-xl font-semibold">Prześlij strój</h1>
                <div class="flex flex-col gap-2">
                    <label :for="`${id}-file`" class="font-medium">Plik stroju</label>
                    <input
                        :id="`${id}-file`"
                        autofocus
                        type="file"
                        accept=".png,.gif,image/png,image/gif"
                        :aria-describedby="`${id}-formats`"
                        :disabled="action === 'upload'"
                        class="w-full rounded border border-surface-300 p-2 text-sm dark:border-surface-700"
                        @change="selectFile"
                    />
                    <p :id="`${id}-formats`" class="text-sm text-muted-color">PNG lub GIF, arkusz 4 × 4, maksymalnie 5 MB.</p>
                </div>

                <div class="flex flex-col gap-2">
                    <p class="font-medium">Katalog docelowy</p>
                    <nav aria-label="Ścieżka katalogu stroju" class="flex flex-wrap items-center gap-1 text-sm">
                        <button type="button" class="font-medium text-primary" :disabled="!!action || !directory" @click="browse('')">img/outfits</button>
                        <template v-for="(segment, index) in directoryParts" :key="index">
                            <span aria-hidden="true">/</span>
                            <button
                                type="button"
                                class="break-all font-medium text-primary"
                                :disabled="!!action || index === directoryParts.length - 1"
                                @click="browse(directoryParts.slice(0, index + 1).join('/'))"
                            >{{ segment }}</button>
                        </template>
                    </nav>
                    <select
                        v-if="directories.length"
                        aria-label="Wybierz podkatalog"
                        class="rounded border border-surface-300 bg-transparent p-2 text-sm dark:border-surface-700"
                        v-model="selectedDirectory"
                        :disabled="!!action"
                        @change="browse(selectedDirectory)"
                    >
                        <option value="" disabled>Wybierz podkatalog</option>
                        <option v-for="path in directories" :key="path" :value="path">{{ path.split('/').pop() }}</option>
                    </select>
                    <div class="flex flex-wrap gap-2">
                        <input
                            v-model="newDirectory"
                            aria-label="Nazwa nowego podkatalogu"
                            placeholder="Nazwa nowego podkatalogu"
                            class="min-w-0 flex-1 rounded border border-surface-300 bg-transparent p-2 text-sm dark:border-surface-700"
                            :disabled="!!action"
                            @keydown.enter.prevent="newDirectory.trim() && !action && createDirectory()"
                        />
                        <Button type="button" label="Utwórz" icon="pi pi-folder-plus" severity="secondary" :disabled="!!action || !newDirectory.trim()" @click="createDirectory" />
                    </div>
                </div>

                <p v-if="error" role="alert" class="rounded bg-red-50 p-3 text-sm text-red-800 dark:bg-red-950 dark:text-red-200">{{ error }}</p>
                <div v-if="action === 'upload'" class="flex flex-col gap-1">
                    <label :for="`${id}-progress`" class="text-sm">{{ progress === 100 ? 'Zapisywanie stroju…' : `Przesyłanie${progress == null ? '…' : ` ${progress}%`}` }}</label>
                    <progress :id="`${id}-progress`" :value.attr="progress" max="100" class="w-full accent-primary" />
                </div>
                <p v-else-if="action" role="status" class="text-sm text-muted-color">{{ action === 'list' ? 'Wczytywanie katalogów…' : 'Tworzenie katalogu…' }}</p>
                <div class="flex justify-end gap-2">
                    <Button type="button" label="Anuluj" severity="secondary" :disabled="!!action" @click="dialog?.close()" />
                    <Button type="submit" label="Prześlij" icon="pi pi-upload" :disabled="!!action || !file" />
                </div>
            </form>
        </dialog>
    </Teleport>
</template>

<style scoped>
dialog:modal {
    overscroll-behavior: contain;
}

dialog::backdrop {
    background: rgb(0 0 0 / 55%);
    overflow: hidden;
    overscroll-behavior: contain;
}
</style>
