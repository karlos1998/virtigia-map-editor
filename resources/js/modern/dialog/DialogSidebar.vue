<script setup lang="ts">
import { computed, ref } from 'vue';
import { nodeTitle, shorten } from './flow';
import { fixLabels } from './fixLabels';
import { useDialogEditor } from './useDialogEditor';

const editor = useDialogEditor();
const tab = ref<'nodes' | 'problems'>('nodes');
const query = ref('');

const important = computed(() => editor.problems.value.filter(problem => problem.severity !== 'info'));
const notes = computed(() => editor.problems.value.filter(problem => problem.severity === 'info'));

const nodes = computed(() => {
    const text = query.value.trim().toLocaleLowerCase('pl');

    return [...editor.nodes.value]
        .sort((left, right) => Number(right.type === 'start') - Number(left.type === 'start') || (editor.paths.value.get(left.id)?.length ?? 999) - (editor.paths.value.get(right.id)?.length ?? 999) || left.id - right.id)
        .map((node) => {
            const answers = node.type === 'special' ? node.data.options ?? [] : [];
            const match = text ? answers.find(option => option.label.toLocaleLowerCase('pl').includes(text)) : undefined;

            return { node, title: nodeTitle(node), answers: answers.length, match };
        })
        .filter(({ node, title, match }) => !text || match || title.toLocaleLowerCase('pl').includes(text) || String(node.id).includes(text.replace('#', '')));
});

const answersLabel = (count: number): string => (count === 1 ? '1 odpowiedź' : `${count} odpowiedzi`);
</script>

<template>
    <div class="mx-side">
        <div class="mx-tabs" role="tablist">
            <button type="button" role="tab" :aria-selected="tab === 'nodes'" :class="{ on: tab === 'nodes' }" @click="tab = 'nodes'">Kwestie</button>
            <button type="button" role="tab" :aria-selected="tab === 'problems'" :class="{ on: tab === 'problems' }" @click="tab = 'problems'">Problemy <span v-if="important.length" class="mx-badge">{{ important.length }}</span></button>
        </div>

        <template v-if="tab === 'nodes'">
            <input v-model="query" type="search" placeholder="Szukaj w tym dialogu" aria-label="Szukaj w tym dialogu">
            <div class="mx-list">
                <button
                    v-for="{ node, title, answers, match } in nodes" :key="node.id" type="button" class="mx-li" :class="{ on: editor.selection.value?.nodeId === node.id }"
                    @click="editor.select({ nodeId: node.id, optionId: match?.id }, true)"
                >
                    <span>{{ shorten(title, 74) }}<small>{{ match ? `„${shorten(match.label, 48)}”` : `#${node.id}${answers ? `, ${answersLabel(answers)}` : ''}` }}</small></span>
                    <i v-if="editor.problemNodes.value.has(node.id)" class="mx-badge" aria-label="Problem">!</i>
                </button>
                <p v-if="!nodes.length" class="mx-fine">Nie ma takiej kwestii ani odpowiedzi.</p>
            </div>
        </template>

        <div v-else class="mx-list">
            <p v-if="!important.length" class="mx-fine">Każda kwestia jest osiągalna i żadna odpowiedź nie urywa rozmowy.</p>
            <template v-for="(list, index) in [important, notes]" :key="index">
                <h4 v-if="index && list.length">Warto wiedzieć</h4>
                <article v-for="problem in list" :key="problem.id" class="mx-issue" :class="problem.severity">
                    <b>{{ problem.title }}</b>
                    <p>{{ problem.text }}</p>
                    <div>
                        <button type="button" class="mx-btn small" @click="editor.select({ nodeId: problem.nodeId, optionId: problem.optionId, edgeId: problem.edgeId }, true)">Pokaż</button>
                        <button v-if="problem.fix" type="button" class="mx-btn small green" @click="editor.fixProblem(problem)">{{ fixLabels[problem.fix] }}</button>
                    </div>
                </article>
            </template>
        </div>
    </div>
</template>
