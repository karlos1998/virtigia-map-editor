import { asActions, type Actions, type Rules, type RuleValue } from './flow.ts';

export type DialogReferences = {
    items: Record<string, { name: string; src: string | null }>;
    quests: Record<string, string>;
    steps: Record<string, { name: string; quest_id: number }>;
    counters: Record<string, string>;
    events: Record<string, string>;
};

export type Chip = { key: string; text: string; tone: 'need' | 'take' | 'give'; image?: string | null };

type RuleDefinition = { key: string; label: string; description: string; initial: () => RuleValue };

export const emptyReferences = (): DialogReferences => ({ items: {}, quests: {}, steps: {}, counters: {}, events: {} });

const plain = (value: unknown, value2: unknown = null) => (): RuleValue => ({ value: structuredClone(value), consume: false, value2: structuredClone(value2) });

export const ruleGroups: { label: string; rules: RuleDefinition[] }[] = [
    {
        label: 'Postać',
        rules: [
            { key: 'level', label: 'Poziom co najmniej', description: 'Postać ma ten poziom albo wyższy.', initial: plain(1) },
            { key: 'levelBelow', label: 'Poziom niższy niż', description: 'Postać nie osiągnęła jeszcze tego poziomu.', initial: plain(100) },
            { key: 'brotherhood', label: 'Karmazynowe bractwo', description: 'Postać należy do bractwa.', initial: plain(true) },
            { key: 'hasActiveBlessing', label: 'Aktywne błogosławieństwo', description: 'Postać ma założone błogosławieństwo.', initial: plain(true) },
            { key: 'birthday', label: 'Urodziny gracza', description: 'Gracz ma dziś urodziny.', initial: plain(true) },
        ],
    },
    {
        label: 'Zadania i liczniki',
        rules: [
            { key: 'questStep', label: 'Quest na etapie', description: 'Gracz jest dokładnie na wybranym etapie albo ma rozpoczęty quest.', initial: plain([]) },
            { key: 'questBeforeStep', label: 'Quest przed etapem', description: 'Quest nie jest rozpoczęty albo gracz jest wcześniej.', initial: plain([]) },
            { key: 'questAfterStep', label: 'Quest za etapem', description: 'Gracz minął już wybrany etap.', initial: plain([]) },
            { key: 'dialogCounter', label: 'Licznik dialogowy', description: 'Wartość licznika jest większa, równa albo mniejsza.', initial: plain(null, ['=', 0]) },
        ],
    },
    {
        label: 'Majątek',
        rules: [
            { key: 'gold', label: 'Złoto', description: 'Ma tyle złota. Można je zabrać.', initial: plain(0) },
            { key: 'items', label: 'Przedmioty w torbie', description: 'Ma je w torbie. Można je zabrać.', initial: plain([], []) },
            { key: 'equippedItems', label: 'Przedmioty na sobie', description: 'Ma je założone.', initial: plain([]) },
            { key: 'honorPoints', label: 'Punkty honoru', description: 'Ma tyle punktów honoru. Można je zabrać.', initial: plain(0) },
            { key: 'dragonTears', label: 'Smocze łzy', description: 'Ma tyle smoczych łez. Można je zabrać.', initial: plain(0) },
        ],
    },
    {
        label: 'Sytuacja',
        rules: [
            { key: 'percentageChance', label: 'Procentowa szansa', description: 'Los decyduje, czy warunek jest spełniony.', initial: plain(50) },
            { key: 'messageContent', label: 'Treść odpowiedzi', description: 'Gracz wpisał podany tekst. Gra wybacza drobne literówki.', initial: plain('') },
            { key: 'timeAfter', label: 'Od godziny', description: 'Według czasu polskiego.', initial: plain('08:00') },
            { key: 'timeBefore', label: 'Przed godziną', description: 'Według czasu polskiego.', initial: plain('20:00') },
            { key: 'weekday', label: 'Dzień tygodnia', description: 'Tylko w wybrane dni.', initial: plain([]) },
            { key: 'seasonalEvent', label: 'Wydarzenie sezonowe', description: 'Wybrane wydarzenie właśnie trwa.', initial: plain(null) },
            { key: 'activePlayersOnMap', label: 'Gracze na mapie', description: 'Na mapie jest dokładnie tylu graczy.', initial: plain(1) },
        ],
    },
];

const definitions = new Map(ruleGroups.flatMap(group => group.rules).map(rule => [rule.key, rule]));

export const consumableRules = ['gold', 'honorPoints', 'items', 'dragonTears'];
export const weekdays = ['poniedziałek', 'wtorek', 'środa', 'czwartek', 'piątek', 'sobota', 'niedziela'];
export const ruleLabel = (key: string): string => definitions.get(key)?.label ?? key;
export const createRule = (key: string): RuleValue => definitions.get(key)?.initial() ?? { value: null, consume: false, value2: null };

const number = (value: unknown): string => Number(value ?? 0).toLocaleString('pl-PL');
const list = (value: unknown): unknown[] => (Array.isArray(value) ? value : value === null || value === undefined || value === '' ? [] : [value]);

export const questName = (key: unknown, references: DialogReferences): string => {
    const text = String(key);
    const id = text.replace(/^[sq]-/, '');

    if (text.startsWith('q-')) {
        return references.quests[id] ?? `quest #${id}`;
    }

    const step = references.steps[id];

    return step ? `${references.quests[step.quest_id] ?? `quest #${step.quest_id}`}: ${step.name}` : `etap #${id}`;
};

/** Brakujące dane, które blokują zapis reguły. */
export const incompleteRule = (key: string, rule: RuleValue): string | null => {
    const missing = rule.value === null || rule.value === undefined || rule.value === '' || (Array.isArray(rule.value) && !rule.value.length);

    return missing ? `Uzupełnij warunek „${ruleLabel(key)}”.` : null;
};

export const incompleteRules = (rules: Rules): string | null =>
    Object.entries(rules).map(([key, rule]) => incompleteRule(key, rule)).find(Boolean) ?? null;

export const describeRule = (key: string, rule: RuleValue, references: DialogReferences): Chip[] => {
    const tone = rule.consume ? 'take' : 'need';
    const verb = rule.consume ? 'zabiera ' : '';
    const chip = (text: string, suffix = '', image?: string | null): Chip => ({ key: `${key}${suffix}`, text, tone, image });
    const quests = (prefix: string, whole: string): Chip[] => {
        const values = list(rule.value);

        return [chip(values.length ? values.map(value => `${String(value).startsWith('q-') ? whole : prefix} „${questName(value, references)}”`).join(' lub ') : 'quest: nie wybrano')];
    };

    switch (key) {
        case 'gold': return [chip(`${verb}${number(rule.value)} złota`)];
        case 'honorPoints': return [chip(`${verb}${number(rule.value)} PH`)];
        case 'dragonTears': return [chip(`${verb}${number(rule.value)} smoczych łez`)];
        case 'level': return [chip(`poziom ${rule.value}+`)];
        case 'levelBelow': return [chip(`poziom poniżej ${rule.value}`)];
        case 'brotherhood': return [chip('członek bractwa')];
        case 'birthday': return [chip('ma dziś urodziny')];
        case 'hasActiveBlessing': return [chip('ma błogosławieństwo')];
        case 'percentageChance': return [chip(`${rule.value}% szans`)];
        case 'messageContent': return [chip(`wpisze „${rule.value}”`)];
        case 'timeAfter': return [chip(`od ${rule.value ?? '?'}`)];
        case 'timeBefore': return [chip(`przed ${rule.value ?? '?'}`)];
        case 'activePlayersOnMap': return [chip(`graczy na mapie: ${rule.value}`)];
        case 'weekday': return [chip(list(rule.value).map(day => weekdays[Number(day) - 1]).join(', ') || 'dzień: nie wybrano')];
        case 'seasonalEvent': return [chip(rule.value ? `trwa „${references.events[String(rule.value)] ?? `wydarzenie #${rule.value}`}”` : 'wydarzenie: nie wybrano')];
        case 'questStep': return quests('etap', 'rozpoczęty');
        case 'questBeforeStep': return quests('przed', 'bez questa');
        case 'questAfterStep': return quests('po', 'bez questa');
        case 'dialogCounter': {
            const [operator, amount] = list(rule.value2);

            return [chip(`${rule.value ? references.counters[String(rule.value)] ?? `licznik #${rule.value}` : 'licznik: nie wybrano'} ${operator ?? '='} ${amount ?? 0}`)];
        }
        case 'items':
        case 'equippedItems': {
            const amounts = list(rule.value2);
            const items = list(rule.value).map((id, index) => {
                const item = references.items[String(id)];
                const name = item?.name ?? `przedmiot #${id}`;

                return chip(key === 'items' ? `${verb}${amounts[index] ?? 1}× ${name}` : `założone: ${name}`, `-${id}`, item?.src);
            });

            return items.length ? items : [chip('przedmioty: nie wybrano')];
        }
        default: return [chip(key)];
    }
};

export const describeRules = (rules: Rules, references: DialogReferences): Chip[] =>
    Object.entries(rules).flatMap(([key, rule]) => describeRule(key, rule, references));

const optionActions: Record<string, string> = {
    HEAL: 'leczy', SELF_KILL: 'zabija gracza', SUBTRACT_EXP: 'cofa doświadczenie', BATTLE: 'zaczyna walkę', KILL_AND_LOOT: 'zabija NPC i daje łup', KILL: 'usuwa NPC',
    SHOW_MAIL: 'otwiera pocztę', SHOW_DEPOSIT: 'otwiera depozyt', SHOW_CLAN_DEPOSIT: 'otwiera depozyt klanowy', SHOW_AUCTIONS: 'otwiera aukcje',
};

/** Akcje, po których gra zamyka rozmowę i nie sprawdza już przejść. */
export const closingActions = Object.keys(optionActions).filter(action => !['HEAL', 'SUBTRACT_EXP'].includes(action));

export const describeActions = (actions: Actions | [] | null | undefined, optionAction: string | null | undefined, references: DialogReferences): Chip[] => {
    const chips: Chip[] = Object.entries(asActions(actions)).flatMap(([key, action]): Chip[] => {
        const chip = (text: string, suffix = '', image?: string | null): Chip => ({ key: `${key}${suffix}`, text, tone: 'give', image });
        const counter = references.counters[String(action.value)] ?? `licznik #${action.value}`;

        switch (key) {
            case 'addItems': {
                const amounts = list(action.value2);

                return list(action.value).map((id, index) => {
                    const item = references.items[String(id)];

                    return chip(`daje ${amounts[index] ?? 1}× ${item?.name ?? `przedmiot #${id}`}`, `-${id}`, item?.src);
                });
            }
            case 'addGold': return [chip(`daje ${number(action.value)} złota`)];
            case 'addHonorPoints': return [chip(`daje ${number(action.value)} PH`)];
            case 'addExp': return [chip(`daje ${number(action.value)} doświadczenia`)];
            case 'addExpPercent': return [chip(`daje ${action.value}% doświadczenia`)];
            case 'addStamina': return [chip(`odnawia ${action.value} min wyczerpania`)];
            case 'setQuestStep': return [chip(`ustawia „${questName(String(action.value).startsWith('s-') ? action.value : `s-${action.value}`, references)}”`)];
            case 'blessing': return [chip(`błogosławi: ${references.items[String(action.value)]?.name ?? `#${action.value}`}`, '', references.items[String(action.value)]?.src)];
            case 'setOutfit': return [chip('zmienia strój')];
            case 'addDialogCounter': return [chip(`${counter} +${action.value2 ?? 1}`)];
            case 'resetDialogCounter': return [chip(`zeruje: ${counter}`)];
            case 'resetAdditionalAttributePoints': return [chip('resetuje punkty cech')];
            default: return [chip(key)];
        }
    });

    if (optionAction) {
        chips.push({ key: `option-${optionAction}`, text: optionActions[optionAction] ?? optionAction, tone: 'give' });
    }

    return chips;
};
