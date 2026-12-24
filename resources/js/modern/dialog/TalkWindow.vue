<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import RuleChips from './RuleChips.vue';
import { FAILURE_HANDLE, shorten, SUCCESS_HANDLE, type DialogOption } from './flow';
import { describeRule, type Chip } from './rules';
import { answer, finishMinigame, needsInput, type RuleCheck } from './simulator';
import { useDialogEditor } from './useDialogEditor';

defineProps<{ npcName: string }>();
const editor = useDialogEditor();
const talk = editor.conversation;
const typing = ref<DialogOption | null>(null);
const input = ref('');
const showHidden = ref(true);

watch(talk, () => {
    typing.value = null;
    input.value = '';
});

const lines = computed(() => (talk.value?.node?.type === 'special' ? talk.value.node.data.content : null));
const failed = (checks: RuleCheck[]): Chip[] => checks.filter(check => !check.passed).flatMap(check => describeRule(check.key, check.rule, editor.references.value));

const choose = (option: DialogOption): void => {
    if (needsInput(option) && typing.value?.id !== option.id) {
        typing.value = option;

        return;
    }

    editor.setConversation(answer(talk.value!, option.id, editor.simulation.value, typing.value ? input.value : null));
};

const finishGame = (won: boolean): void => editor.setConversation(finishMinigame(talk.value!, won ? SUCCESS_HANDLE : FAILURE_HANDLE, won ? 'Wygrana w minigrze' : 'Przegrana w minigrze', editor.simulation.value));

const icon = (option: DialogOption): string => {
    const target = option.edges[0]?.node?.type;

    return !option.edges.length && !option.additional_action ? 'exit' : target === 'shop' || target === 'hotel' ? 'shop' : talk.value!.options.length === 1 ? 'next' : '';
};
</script>

<template>
    <div v-if="talk" class="dlg-talk">
        <p v-if="lines" class="dlg-msg"><b>{{ npcName }}:</b> {{ lines }}</p>
        <template v-if="talk.ending">
            <p class="dlg-msg">{{ talk.ending }}</p>
            <button type="button" class="mx-btn green" @click="editor.restartConversation()">Zacznij od nowa</button>
        </template>
        <template v-else-if="talk.node?.type === 'minigame'">
            <p class="dlg-msg">Gracz dostaje minigrę. Jak mu poszło?</p>
            <button type="button" class="mx-btn green" @click="finishGame(true)">Wygrana</button> <button type="button" class="mx-btn red" @click="finishGame(false)">Przegrana</button>
        </template>
        <template v-else>
            <template v-for="(option, index) in talk.options" :key="option.id">
                <button type="button" class="dlg-line" @click="choose(option)"><i class="dlg-icon" :class="icon(option)" />{{ index + 1 }}. {{ option.label }}</button>
                <form v-if="typing?.id === option.id" class="dlg-typing" @submit.prevent="choose(option)"><input v-model="input" autofocus placeholder="Co wpisuje gracz?" aria-label="Odpowiedź gracza"><button type="submit" class="mx-btn small green">Wyślij</button></form>
            </template>
            <button v-if="!talk.options.length" type="button" class="dlg-line" @click="editor.setConversation({ ...talk, ending: 'Rozmowa zakończona.' })"><i class="dlg-icon exit" />1. Koniec.</button>
            <div v-if="talk.hidden.length" class="dlg-hidden">
                <button type="button" :aria-expanded="showHidden" @click="showHidden = !showHidden">Tego gracz teraz nie widzi ({{ talk.hidden.length }}) {{ showHidden ? '▴' : '▾' }}</button>
                <template v-if="showHidden">
                    <div v-for="{ option, checks } in talk.hidden" :key="option.id">{{ shorten(option.label, 62) }} <RuleChips :chips="failed(checks)" label="brakuje:" /></div>
                </template>
            </div>
        </template>
    </div>
</template>
