/** Próba rozmowy na postaci testowej. Odwzorowuje RuleService i DialogService z silnika gry. */
import { asActions, asRules, exitsOf, orderTransitions, sortOptions, type Actions, type DialogEdge, type DialogNode, type DialogOption, type Exit, type Rules, type RuleValue } from './flow.ts';
import { closingActions } from './rules.ts';

export type TestCharacter = {
    level: number;
    gold: number;
    honorPoints: number;
    dragonTears: number;
    profession: string;
    brotherhood: boolean;
    birthday: boolean;
    blessing: boolean;
    playersOnMap: number;
    weekday: number;
    time: string;
    items: Record<number, number>;
    equipped: number[];
    quests: Record<number, number>;
    counters: Record<number, number>;
    events: number[];
};

export type RuleCheck = { key: string; rule: RuleValue; passed: boolean };
export type TransitionTry = { edge: DialogEdge; checks: RuleCheck[]; passed: boolean };
export type LogEntry = {
    title: string;
    nodeId: number;
    takes: Rules;
    actions: Actions;
    optionAction: string | null;
    tries: TransitionTry[];
    note: string | null;
    edgeId: number | null;
};
export type Conversation = { character: TestCharacter; node: DialogNode | null; options: DialogOption[]; hidden: { option: DialogOption; checks: RuleCheck[] }[]; visited: number[]; edges: number[]; log: LogEntry[]; ending: string | null };
export type SimulationContext = { nodes: DialogNode[]; stepQuests: Record<number, number>; random: () => number };

export const createCharacter = (): TestCharacter => ({
    level: 100, gold: 100_000, honorPoints: 0, dragonTears: 0, profession: 'w', brotherhood: false, birthday: false, blessing: false, playersOnMap: 1,
    weekday: 1, time: '12:00', items: {}, equipped: [], quests: {}, counters: {}, events: [],
});

const numbers = (value: unknown): number[] => (Array.isArray(value) ? value.filter(item => typeof item === 'number') : []);

const normalize = (text: string): string => text.trim().toLowerCase().normalize('NFD').replace(/\p{M}/gu, '').replace(/[^a-z0-9\s]/g, '').replace(/\s+/g, ' ');

const distance = (left: string, right: string): number => {
    let row = Array.from({ length: right.length + 1 }, (_, index) => index);

    for (let i = 1; i <= left.length; i++) {
        const next = [i];

        for (let j = 1; j <= right.length; j++) {
            next[j] = Math.min(next[j - 1] + 1, row[j] + 1, row[j - 1] + (left[i - 1] === right[j - 1] ? 0 : 1));
        }

        row = next;
    }

    return row[right.length];
};

const matchesMessage = (expected: unknown, input: string | null): boolean => {
    if (expected === null || expected === undefined || input === null) {
        return false;
    }

    const wanted = normalize(String(expected));

    return distance(wanted, normalize(input)) <= (wanted.length > 6 ? 2 : 1);
};

const matchesQuest = (key: string, value: unknown, character: TestCharacter, stepQuests: Record<number, number>): boolean => {
    const compare = (current: number, step: number): boolean => (key === 'questStep' ? current === step : key === 'questBeforeStep' ? current < step : current > step);
    const parse = (entry: string): number => Number(entry.slice(2));

    if (typeof value === 'string') {
        const id = parse(value);

        if (value.startsWith('s-')) {
            return Object.values(character.quests).some(step => compare(step, id));
        }

        return key === 'questStep' ? character.quests[id] !== undefined : character.quests[id] === undefined;
    }

    if (!Array.isArray(value)) {
        return false;
    }

    const entries = value.filter((entry): entry is string => typeof entry === 'string');
    const quests = entries.filter(entry => entry.startsWith('q-')).map(parse);

    if (quests.length && quests.every(id => (character.quests[id] !== undefined) === (key === 'questStep'))) {
        return true;
    }

    return entries.filter(entry => entry.startsWith('s-')).map(parse).some((step) => {
        const current = character.quests[stepQuests[step]];

        return current !== undefined && compare(current, step);
    });
};

export const checkRule = (key: string, rule: RuleValue, character: TestCharacter, context: Pick<SimulationContext, 'stepQuests' | 'random'>, input: string | null = null): boolean => {
    const value = rule.value;
    const amount = typeof value === 'number' ? value : null;

    switch (key) {
        case 'gold': return amount !== null && character.gold >= amount;
        case 'honorPoints': return amount !== null && amount >= 0 && character.honorPoints >= amount;
        case 'dragonTears': return amount !== null && character.dragonTears >= amount;
        case 'level': return amount !== null && character.level >= amount;
        case 'levelBelow': return amount !== null && character.level < amount;
        case 'brotherhood': return character.brotherhood;
        case 'birthday': return character.birthday;
        case 'hasActiveBlessing': return value === true && character.blessing;
        case 'activePlayersOnMap': return amount !== null && amount >= 0 && character.playersOnMap === amount;
        case 'percentageChance': return amount !== null && Math.floor(context.random() * 100) + 1 <= Math.max(0, Math.min(100, Math.trunc(amount)));
        case 'timeAfter': return typeof value === 'string' && character.time >= value;
        case 'timeBefore': return typeof value === 'string' && character.time < value;
        case 'weekday': return Array.isArray(value) && value.some(day => Number(day) === character.weekday);
        case 'seasonalEvent': return amount !== null && character.events.includes(amount);
        case 'messageContent': return matchesMessage(value, input);
        case 'items': {
            const amounts = Array.isArray(rule.value2) ? numbers(rule.value2) : null;

            return Array.isArray(value) && numbers(value).every((id, index) => (character.items[id] ?? 0) >= (amounts ? amounts[index] ?? 1 : 1));
        }
        case 'equippedItems': return Array.isArray(value) && value.length > 0 && value.every(id => character.equipped.includes(Number(id)));
        case 'questStep':
        case 'questBeforeStep':
        case 'questAfterStep': return matchesQuest(key, value, character, context.stepQuests);
        case 'dialogCounter': {
            if (amount === null || !Array.isArray(rule.value2)) {
                return false;
            }

            const [operator, required] = rule.value2 as [string, number];
            const current = character.counters[amount] ?? 0;

            return operator === '>' ? current > required : operator === '<' ? current < required : operator === '=' && current === required;
        }
        default: return true;
    }
};

const check = (rules: Rules, character: TestCharacter, context: SimulationContext, input: string | null = null, onOption = false): RuleCheck[] =>
    Object.entries(rules).map(([key, rule]) => ({ key, rule, passed: (onOption && key === 'messageContent') || checkRule(key, rule, character, context, input) }));

const consumedRules = (rules: Rules): Rules => Object.fromEntries(Object.entries(rules).filter(([, rule]) => rule.consume));

const consume = (rules: Rules, character: TestCharacter): void => {
    Object.entries(consumedRules(rules)).forEach(([key, rule]) => {
        if (key === 'items') {
            const amounts = numbers(rule.value2);
            numbers(rule.value).forEach((id, index) => {
                character.items[id] = Math.max(0, (character.items[id] ?? 0) - (amounts[index] ?? 1));
            });
        } else if (key === 'gold' || key === 'honorPoints' || key === 'dragonTears') {
            character[key] = Math.max(0, character[key] - Number(rule.value));
        }
    });
};

const applyActions = (actions: Actions, character: TestCharacter, context: SimulationContext): void => {
    Object.entries(actions).forEach(([key, action]) => {
        const id = Number(String(action.value).replace(/^s-/, ''));

        if (key === 'addItems') {
            const amounts = numbers(action.value2);
            numbers(action.value).forEach((itemId, index) => {
                character.items[itemId] = (character.items[itemId] ?? 0) + (amounts[index] ?? 1);
            });
        } else if (key === 'addGold') {
            character.gold += Number(action.value);
        } else if (key === 'addHonorPoints') {
            character.honorPoints += Number(action.value);
        } else if (key === 'setQuestStep' && context.stepQuests[id] !== undefined) {
            character.quests[context.stepQuests[id]] = id;
        } else if (key === 'addDialogCounter') {
            character.counters[id] = (character.counters[id] ?? 0) + Number(action.value2 ?? 1);
        } else if (key === 'resetDialogCounter') {
            character.counters[id] = 0;
        } else if (key === 'blessing') {
            character.blessing = true;
        }
    });
};

const entry = (title: string, nodeId: number): LogEntry => ({ title, nodeId, takes: {}, actions: {}, optionAction: null, tries: [], note: null, edgeId: null });

const tryTransitions = (exit: Exit, conversation: Conversation, context: SimulationContext, input: string | null, log: LogEntry): DialogEdge | null => {
    for (const edge of orderTransitions(exit.edges)) {
        const checks = check(asRules(edge.rules), conversation.character, context, input);
        const passed = checks.every(item => item.passed);
        log.tries.push({ edge, checks, passed });

        if (passed) {
            return edge;
        }
    }

    return null;
};

const drawTransition = (edges: DialogEdge[], random: () => number): DialogEdge | null => {
    const weighted = edges.map(edge => ({ edge, chance: Number(asRules(edge.rules).percentageChance?.value ?? 0) })).filter(({ chance }) => chance > 0);

    if (!weighted.length) {
        return edges[Math.floor(random() * edges.length)] ?? null;
    }

    const roll = Math.floor(random() * 100) + 1;
    let total = 0;

    return weighted.find(({ chance }) => roll <= (total += chance))?.edge ?? null;
};

const finish = (conversation: Conversation, reason: string): void => {
    conversation.ending = reason;
    conversation.options = [];
    conversation.hidden = [];
};

const enter = (edge: DialogEdge | null, conversation: Conversation, context: SimulationContext, log: LogEntry, depth = 0): void => {
    if (!edge) {
        finish(conversation, log.tries.length ? 'Żadne przejście nie pasuje. Okno zamyka się bez komunikatu.' : 'Rozmowa zakończona.');

        return;
    }

    log.edgeId = edge.edge_id;
    conversation.edges.push(edge.edge_id);
    const consumed = consumedRules(asRules(edge.rules));
    Object.assign(log.takes, consumed);
    consume(asRules(edge.rules), conversation.character);

    const node = context.nodes.find(candidate => candidate.id === edge.node?.id);

    if (!node || depth > 50) {
        conversation.node = null;
        finish(conversation, node ? 'Przejścia tworzą pętlę bez wyjścia.' : 'Przejście prowadzi do nieistniejącej kwestii.');

        return;
    }

    conversation.node = node;
    conversation.visited.push(node.id);

    if (node.type === 'randomizer') {
        const next = entry('Losowanie', node.id);
        conversation.log.push(next);
        const drawn = drawTransition(node.data.edges ?? [], context.random);
        next.note = drawn ? null : 'Los trafił w nieprzypisaną część szans.';
        enter(drawn, conversation, context, next, depth + 1);

        return;
    }

    if (node.type === 'profession') {
        const next = entry('Wybór według profesji', node.id);
        conversation.log.push(next);
        const exit = exitsOf(node).find(candidate => candidate.option?.label === conversation.character.profession);
        enter(exit ? tryTransitions(exit, conversation, context, null, next) : null, conversation, context, next, depth + 1);

        return;
    }

    if (node.type === 'minigame') {
        conversation.options = [];
        conversation.hidden = [];

        return;
    }

    if (node.type !== 'special') {
        const endings: Record<string, string> = {
            shop: node.data.shop ? `Otwiera się sklep „${node.data.shop.name}”.` : 'Nie wybrano sklepu, rozmowa się kończy.',
            hotel: node.data.hotel ? `Otwiera się hotel „${node.data.hotel.name}”.` : 'Nie wybrano hotelu, rozmowa się kończy.',
            teleportation: node.data.action_data?.teleportation?.mapId ? `Gracz trafia na mapę „${node.data.action_data.teleportation.mapName ?? `#${node.data.action_data.teleportation.mapId}`}”.` : 'Nie wybrano celu teleportu, rozmowa się kończy.',
        };
        finish(conversation, endings[node.type] ?? 'Rozmowa zakończona.');

        return;
    }

    // Gra ustala widoczne odpowiedzi przed wykonaniem akcji kwestii.
    const visibility = sortOptions(node.data.options ?? [])
        .map(option => ({ option, checks: check(asRules(option.rules), conversation.character, context, null, true) }));
    conversation.options = visibility.filter(({ checks }) => checks.every(item => item.passed)).map(({ option }) => option);
    conversation.hidden = visibility.filter(({ checks }) => !checks.every(item => item.passed));

    const actions = asActions(node.data.additional_actions);
    Object.assign(log.actions, actions);
    applyActions(actions, conversation.character, context);
};

export const startConversation = (character: TestCharacter, context: SimulationContext): Conversation => {
    const conversation: Conversation = { character: structuredClone(character), node: null, options: [], hidden: [], visited: [], edges: [], log: [], ending: null };
    const start = context.nodes.find(node => node.type === 'start');

    if (!start) {
        finish(conversation, 'Dialog nie ma początku.');

        return conversation;
    }

    conversation.visited.push(start.id);
    const log = entry('Gracz zagaduje NPC', start.id);
    conversation.log.push(log);
    enter(tryTransitions(exitsOf(start)[0], conversation, context, null, log), conversation, context, log);

    return conversation;
};

export const answer = (previous: Conversation, optionId: number, context: SimulationContext, input: string | null = null): Conversation => {
    // Postać i dziennik są kopiowane, kwestie dialogu pozostają wspólne i niezmieniane.
    const conversation: Conversation = { ...previous, character: structuredClone(previous.character), visited: [...previous.visited], edges: [...previous.edges], log: [...previous.log] };
    const option = previous.options.find(candidate => candidate.id === optionId);

    if (!previous.node || !option) {
        return previous;
    }

    const log = entry(option.label, previous.node.id);
    log.takes = consumedRules(asRules(option.rules));
    log.actions = { ...asActions(option.additional_actions) };
    log.optionAction = option.additional_action || null;
    conversation.log.push(log);
    consume(asRules(option.rules), conversation.character);
    applyActions(log.actions, conversation.character, context);

    if (log.optionAction && closingActions.includes(log.optionAction)) {
        finish(conversation, 'Akcja odpowiedzi zamyka rozmowę.');

        return conversation;
    }

    enter(tryTransitions({ node: previous.node, option, kind: 'option', handle: null, edges: option.edges }, conversation, context, input, log), conversation, context, log);

    return conversation;
};

export const finishMinigame = (previous: Conversation, handle: string, title: string, context: SimulationContext): Conversation => {
    if (previous.node?.type !== 'minigame') {
        return previous;
    }

    const conversation: Conversation = { ...previous, character: structuredClone(previous.character), visited: [...previous.visited], edges: [...previous.edges], log: [...previous.log] };
    const log = entry(title, previous.node.id);
    conversation.log.push(log);
    const exit = exitsOf(previous.node).find(candidate => candidate.handle === handle)!;
    enter(tryTransitions(exit, conversation, context, null, log), conversation, context, log);

    return conversation;
};

export const needsInput = (option: DialogOption): boolean => option.edges.some(edge => asRules(edge.rules).messageContent !== undefined);
