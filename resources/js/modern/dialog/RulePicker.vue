<script setup lang="ts">
import { computed, ref } from 'vue';
import { ruleGroups } from './rules';

const props = defineProps<{ used: string[]; hidden?: string[] }>();
const visible = defineModel<boolean>('visible', { required: true });
const emit = defineEmits<{ pick: [key: string] }>();
const query = ref('');

const groups = computed(() => {
    const text = query.value.trim().toLocaleLowerCase('pl');

    return ruleGroups
        .map(group => ({ ...group, rules: group.rules.filter(rule => !props.hidden?.includes(rule.key) && `${rule.label} ${rule.description}`.toLocaleLowerCase('pl').includes(text)) }))
        .filter(group => group.rules.length);
});

const pick = (key: string): void => {
    emit('pick', key);
    visible.value = false;
    query.value = '';
};
</script>

<template>
    <Dialog v-model:visible="visible" modal dismissable-mask header="Dodaj warunek" :style="{ width: '660px', maxWidth: '95vw' }">
        <InputText v-model="query" autofocus class="mb-3 w-full" placeholder="Szukaj, np. złoto, poziom, quest" aria-label="Szukaj warunku" />
        <div class="dlg-pick">
            <template v-for="group in groups" :key="group.label">
                <h4>{{ group.label }}</h4>
                <button v-for="rule in group.rules" :key="rule.key" type="button" :disabled="used.includes(rule.key)" @click="pick(rule.key)">
                    {{ rule.label }}<small>{{ used.includes(rule.key) ? 'Już dodany' : rule.description }}</small>
                </button>
            </template>
            <p v-if="!groups.length">Nie ma takiego warunku.</p>
        </div>
    </Dialog>
</template>
