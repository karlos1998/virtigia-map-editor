import { test } from 'node:test';
import assert from 'node:assert/strict';
import { findPaths, findProblems, implies, orderTransitions, summarizePath, type DialogEdge, type DialogNode, type DialogOption, type Rules } from '../../resources/js/modern/dialog/flow.ts';
import { answer, checkRule, createCharacter, finishMinigame, startConversation, type SimulationContext } from '../../resources/js/modern/dialog/simulator.ts';
import { describeRules, emptyReferences, incompleteRules } from '../../resources/js/modern/dialog/rules.ts';

const edge = (id: number, target: number, rules: Rules = {}, handle: string | null = null): DialogEdge => ({ edge_id: id, source_handle: handle, rules, node: { id: target, type: 'special', content: null } });
const option = (id: number, nodeId: number, edges: DialogEdge[] = [], extra: Partial<DialogOption> = {}): DialogOption => ({ id, node_id: nodeId, label: `Odpowiedź ${id}`, rules: {}, edges, ...extra });
const node = (id: number, type: string, data: Partial<DialogNode['data']> = {}): DialogNode => ({ id, type, position: { x: 0, y: 0 }, data: { dialog_id: 1, ...data } });
const start = (...edges: DialogEdge[]): DialogNode => node(1, 'start', { edges });
const special = (id: number, options: DialogOption[], extra: Partial<DialogNode['data']> = {}): DialogNode => node(id, 'special', { content: `Kwestia ${id}`, options, ...extra });
const context = (nodes: DialogNode[], random = () => 0): SimulationContext => ({ nodes, stepQuests: { 10: 5, 11: 5, 90: 9 }, random });
const problemIds = (nodes: DialogNode[]): string[] => findProblems(nodes).map(problem => problem.id);

test('transitions with more rules are tried first', () => {
    const ordered = orderTransitions([edge(1, 2), edge(2, 3, { gold: { value: 1 } }), edge(3, 4, { gold: { value: 1 }, level: { value: 5 } }), edge(0, 5)]);

    assert.deepEqual(ordered.map(item => item.edge_id), [3, 2, 0, 1]);
});

test('path prefers the way with the fewest conditions and lists what blocks it', () => {
    const nodes = [
        start(edge(1, 2)),
        special(2, [
            option(20, 2, [edge(2, 4, { level: { value: 50 }, gold: { value: 10 } })]),
            option(21, 2, [edge(3, 3), edge(4, 2, { gold: { value: 5 } })]),
        ]),
        special(3, [option(30, 3, [edge(5, 4)])]),
        special(4, [option(40, 4)]),
    ];
    const path = findPaths(nodes).get(4)!;

    assert.deepEqual(path.map(step => step.edge.edge_id), [1, 3, 5]);
    assert.deepEqual(path[1].blockers.map(item => item.edge_id), [4]);
});

test('path summary separates costs and finds conflicting requirements', () => {
    const nodes = [
        start(edge(1, 2, { level: { value: 50 } })),
        special(2, [option(20, 2, [edge(2, 3, { levelBelow: { value: 40 } })], { rules: { gold: { value: 100, consume: true } } })]),
        special(3, [option(30, 3)]),
    ];
    const summary = summarizePath(findPaths(nodes).get(3)!);

    assert.deepEqual(summary.takes, [{ gold: { value: 100, consume: true } }]);
    assert.equal(summary.requires.length, 2);
    assert.match(summary.conflict!, /Poziom co najmniej 50/);
});

test('a loop does not hide unreachable statements', () => {
    const nodes = [start(edge(1, 2)), special(2, [option(20, 2, [edge(2, 2)])]), special(3, [option(30, 3, [edge(3, 4)])]), special(4, [option(40, 4, [edge(4, 3)])])];

    assert.deepEqual(problemIds(nodes), ['orphan-3', 'orphan-4']);
});

test('missing fallback is worse when the option already takes something', () => {
    const conditional = [edge(2, 2, { level: { value: 5 } })];
    const free = findProblems([start(edge(1, 2)), special(2, [option(20, 2, conditional)])]);
    const paid = findProblems([start(edge(1, 2)), special(2, [option(20, 2, conditional, { rules: { gold: { value: 5, consume: true } } })])]);

    assert.equal(free.find(problem => problem.id === 'gap-20')?.severity, 'warn');
    assert.equal(paid.find(problem => problem.id === 'gap-20')?.severity, 'error');
});

test('dead, impossible and random transitions are reported', () => {
    const nodes = [
        start(edge(1, 2)),
        special(2, [
            option(20, 2, [edge(2, 2), edge(3, 3)]),
            option(21, 2, [edge(4, 3, { level: { value: 50 }, levelBelow: { value: 40 } }), edge(5, 3)]),
            option(22, 2, [edge(6, 3, { level: { value: 10 } }), edge(7, 3, { level: { value: 30 } }), edge(8, 3)]),
        ]),
        node(3, 'randomizer', { edges: [edge(9, 2, { percentageChance: { value: 30 } }), edge(10, 2)] }),
    ];
    const ids = problemIds(nodes);

    ['shadow-3', 'never-4', 'shadow-7', 'random-sum-3', 'random-zero-10'].forEach(id => assert.ok(ids.includes(id), id));
    assert.ok(!ids.includes('shadow-6'));
});

test('implication never assumes that a random condition succeeds', () => {
    assert.equal(implies({ level: { value: 50 }, percentageChance: { value: 50 } }, { percentageChance: { value: 50 } }), false);
    assert.equal(implies({ gold: { value: 50 } }, { gold: { value: 20 } }), true);
    assert.equal(implies({ gold: { value: 20 } }, { gold: { value: 50 } }), false);
});

test('conversation takes costs before checking transitions', () => {
    const nodes = [
        start(edge(1, 2)),
        special(2, [option(20, 2, [edge(2, 3, { gold: { value: 60 } })], { rules: { gold: { value: 50, consume: true } } })]),
        special(3, [option(30, 3)]),
    ];
    const conversation = startConversation({ ...createCharacter(), gold: 100 }, context(nodes));
    const result = answer(conversation, 20, context(nodes));

    assert.equal(result.character.gold, 50);
    assert.match(result.ending!, /Żadne przejście nie pasuje/);
    assert.equal(conversation.character.gold, 100);
});

test('statement rewards apply after visible answers are chosen', () => {
    const nodes = [
        start(edge(1, 2)),
        special(2, [option(20, 2, [edge(2, 2)]), option(21, 2, [], { rules: { questStep: { value: ['s-10'] } } })], { additional_actions: { setQuestStep: { value: 10 } } }),
    ];
    const first = startConversation(createCharacter(), context(nodes));
    const second = answer(first, 20, context(nodes));

    assert.deepEqual(first.options.map(item => item.id), [20]);
    assert.deepEqual(first.character.quests, { 5: 10 });
    assert.deepEqual(second.options.map(item => item.id), [20, 21]);
});

test('closing actions end the conversation before transitions', () => {
    const nodes = [start(edge(1, 2)), special(2, [option(20, 2, [edge(2, 2)], { additional_action: 'BATTLE' }), option(21, 2, [edge(3, 2)], { additional_action: 'HEAL' })])];
    const conversation = startConversation(createCharacter(), context(nodes));

    assert.match(answer(conversation, 20, context(nodes)).ending!, /zamyka rozmowę/);
    assert.equal(answer(conversation, 21, context(nodes)).ending, null);
});

test('profession, random and minigame statements follow the engine', () => {
    const nodes = [
        start(edge(1, 2)),
        node(2, 'profession', { options: [option(20, 2, [edge(2, 3)], { label: 'w' }), option(21, 2, [], { label: 'm' })] }),
        node(3, 'randomizer', { edges: [edge(3, 4, { percentageChance: { value: 40 } }), edge(4, 5, { percentageChance: { value: 40 } })] }),
        node(4, 'minigame', { edges: [edge(5, 6, {}, 'source-success')] }),
        special(5, [option(50, 5)]),
        special(6, [option(60, 6)]),
    ];

    assert.equal(startConversation(createCharacter(), context(nodes, () => 0.5)).node?.id, 5);
    assert.match(startConversation(createCharacter(), context(nodes, () => 0.95)).ending!, /Rozmowa zakończona/);
    assert.ok(startConversation({ ...createCharacter(), profession: 'm' }, context(nodes)).ending);

    const minigame = startConversation(createCharacter(), context(nodes));
    assert.equal(finishMinigame(minigame, 'source-success', 'Wygrana', context(nodes)).node?.id, 6);
    assert.ok(finishMinigame(minigame, 'source-fail', 'Przegrana', context(nodes)).ending);
});

test('rules match the engine edge cases', () => {
    const character = { ...createCharacter(), quests: { 5: 11 }, items: { 7: 2 }, time: '20:00', weekday: 7 };
    const passes = (key: string, value: unknown, value2: unknown = null, input: string | null = null): boolean => checkRule(key, { value, value2 }, character, context([]), input);

    assert.equal(passes('questStep', ['s-11']), true);
    assert.equal(passes('questBeforeStep', ['s-90']), false);
    assert.equal(passes('questBeforeStep', 's-90'), true);
    assert.equal(passes('questBeforeStep', ['q-9']), true);
    assert.equal(passes('questAfterStep', ['s-10']), true);
    assert.equal(passes('questStep', 'q-5'), true);
    assert.equal(passes('items', [7], [2]), true);
    assert.equal(passes('items', [7], [3]), false);
    assert.equal(passes('equippedItems', []), false);
    assert.equal(passes('timeAfter', '20:00'), true);
    assert.equal(passes('timeBefore', '20:00'), false);
    assert.equal(passes('weekday', ['7']), true);
    assert.equal(passes('dialogCounter', 3, ['=', 0]), true);
    assert.equal(passes('messageContent', 'Żółty smok', null, 'zolty smoq'), true);
    assert.equal(passes('messageContent', 'smok', null, null), false);
});

test('rules are described with names instead of identifiers', () => {
    const references = { ...emptyReferences(), items: { 7: { name: 'Kryształ', src: null } }, quests: { 5: 'Zguba' }, steps: { 10: { name: 'Szukaj', quest_id: 5 } } };
    const chips = describeRules({ items: { value: [7], value2: [3], consume: true }, questStep: { value: 's-10' } }, references);

    assert.deepEqual(chips.map(chip => [chip.text, chip.tone]), [['zabiera 3× Kryształ', 'take'], ['etap „Zguba: Szukaj”', 'need']]);
    assert.equal(incompleteRules({ items: { value: [] } }), 'Uzupełnij warunek „Przedmioty w torbie”.');
    assert.equal(incompleteRules({ gold: { value: 0 } }), null);
});
