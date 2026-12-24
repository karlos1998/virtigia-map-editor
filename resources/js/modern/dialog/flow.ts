/** Czysta analiza grafu dialogu. Kolejność przejść odwzorowuje DialogService z silnika gry. */

export type RuleValue = { value: unknown; consume?: boolean; value2?: unknown };
export type Rules = Record<string, RuleValue>;
export type ActionValue = { value: unknown; value2?: unknown; bindings?: string[]; [key: string]: unknown };
export type Actions = Record<string, ActionValue>;

export type DialogEdge = {
    edge_id: number;
    source_handle?: string | null;
    node?: { id: number; type: string; content: string | null } | null;
    rules: Rules | [] | null;
};

export type DialogOption = {
    id: number;
    node_id: number;
    label: string;
    order?: number | null;
    cooldown?: number | null;
    additional_action?: string | null;
    additional_actions?: Actions | [] | null;
    rules: Rules | [] | null;
    edges: DialogEdge[];
};

export type DialogNode = {
    id: number;
    type: string;
    position: { x: number; y: number };
    data: {
        dialog_id: number;
        content?: string | null;
        options?: DialogOption[];
        edges?: DialogEdge[];
        additional_actions?: Actions | [] | null;
        action_data?: Record<string, any> | null;
        shop?: { id: number; name: string; items_count: number };
        hotel?: { id: number; name: string; rooms_count: number };
    };
};

export type ExitKind = 'start' | 'option' | 'profession' | 'randomizer' | 'minigame';
export type Exit = { node: DialogNode; kind: ExitKind; option: DialogOption | null; handle: string | null; edges: DialogEdge[] };
export type PathStep = { exit: Exit; edge: DialogEdge; blockers: DialogEdge[] };
export type ProblemFix = 'add-fallback' | 'delete-node' | 'delete-edge' | 'balance';
export type Problem = {
    id: string;
    severity: 'error' | 'warn' | 'info';
    title: string;
    text: string;
    nodeId: number;
    optionId?: number;
    edgeId?: number;
    fix?: ProblemFix;
};

export const SUCCESS_HANDLE = 'source-success';
export const FAILURE_HANDLE = 'source-fail';

export const asRules = (rules: Rules | [] | null | undefined): Rules => (rules && !Array.isArray(rules) ? rules : {});
export const asActions = (actions: Actions | [] | null | undefined): Actions => (actions && !Array.isArray(actions) ? actions : {});
export const ruleCount = (edge: Pick<DialogEdge, 'rules'>): number => Object.keys(asRules(edge.rules)).length;
export const shorten = (text: string, length = 60): string => (text.length > length ? `${text.slice(0, length - 1).trimEnd()}…` : text);

/** Gra najpierw próbuje przejść z większą liczbą reguł, potem według kolejności utworzenia. */
export const orderTransitions = (edges: DialogEdge[]): DialogEdge[] =>
    [...edges].sort((left, right) => ruleCount(right) - ruleCount(left) || left.edge_id - right.edge_id);

export const nodeTitle = (node: Pick<DialogNode, 'type' | 'data'> | undefined): string => {
    if (!node) {
        return 'Brak kwestii';
    }

    switch (node.type) {
        case 'start': return 'Początek rozmowy';
        case 'shop': return node.data.shop ? `Sklep: ${node.data.shop.name}` : 'Sklep (nie wybrano)';
        case 'hotel': return node.data.hotel ? `Hotel: ${node.data.hotel.name}` : 'Hotel (nie wybrano)';
        case 'teleportation': return `Teleport: ${node.data.action_data?.teleportation?.mapName ?? 'nie wybrano mapy'}`;
        case 'randomizer': return 'Losowanie';
        case 'profession': return 'Wybór według profesji';
        case 'minigame': return 'Minigra';
        default: return node.data.content?.trim() || 'Pusta kwestia';
    }
};

/** Kolejność odpowiedzi w oknie gry. */
export const sortOptions = (options: DialogOption[]): DialogOption[] =>
    [...options].sort((left, right) => (left.order ?? -1) - (right.order ?? -1) || left.id - right.id);

export const exitsOf = (node: DialogNode): Exit[] => {
    if (node.type === 'special' || node.type === 'profession') {
        return sortOptions(node.data.options ?? []).map(option => ({
            node, option, handle: null, edges: option.edges ?? [], kind: node.type === 'special' ? 'option' : 'profession',
        }));
    }

    if (node.type === 'minigame') {
        return [SUCCESS_HANDLE, FAILURE_HANDLE].map(handle => ({
            node, option: null, handle, kind: 'minigame', edges: (node.data.edges ?? []).filter(edge => edge.source_handle === handle),
        }));
    }

    if (node.type === 'start' || node.type === 'randomizer') {
        return [{ node, option: null, handle: null, edges: node.data.edges ?? [], kind: node.type }];
    }

    return [];
};

export const hasFallback = (exit: Exit): boolean => exit.edges.some(edge => ruleCount(edge) === 0);

const listOf = (value: unknown): unknown[] => (Array.isArray(value) ? value : value === null || value === undefined ? [] : [value]);
const same = (left: unknown, right: unknown): boolean => JSON.stringify(left ?? null) === JSON.stringify(right ?? null);

/** Czy spełnienie reguł `stronger` zawsze oznacza spełnienie `weaker`. */
export const implies = (stronger: Rules, weaker: Rules): boolean => Object.entries(weaker).every(([key, rule]) => {
    const other = stronger[key];

    if (!other || key === 'percentageChance') {
        return key === 'percentageChance' && Number(rule.value) >= 100;
    }

    if (['gold', 'honorPoints', 'level', 'dragonTears'].includes(key)) {
        return Number(other.value) >= Number(rule.value);
    }

    if (key === 'levelBelow') {
        return Number(other.value) <= Number(rule.value);
    }

    if (key === 'timeAfter') {
        return String(other.value) >= String(rule.value);
    }

    if (key === 'timeBefore') {
        return String(other.value) <= String(rule.value);
    }

    return same(other.value, rule.value) && same(other.value2, rule.value2);
});

/** Powód, dla którego zestaw reguł nigdy nie może zostać spełniony. */
export const contradiction = (rules: Rules): string | null => {
    if (rules.level && rules.levelBelow && Number(rules.level.value) >= Number(rules.levelBelow.value)) {
        return `Poziom co najmniej ${rules.level.value} i jednocześnie niższy niż ${rules.levelBelow.value}.`;
    }

    if (rules.timeAfter && rules.timeBefore && String(rules.timeAfter.value) >= String(rules.timeBefore.value)) {
        return `Po godzinie ${rules.timeAfter.value} i jednocześnie przed ${rules.timeBefore.value} tego samego dnia. Zakres przez północ wymaga dwóch przejść.`;
    }

    if (rules.percentageChance && Number(rules.percentageChance.value) <= 0) {
        return 'Szansa wynosi 0%.';
    }

    const empty = ['equippedItems', 'questStep', 'questBeforeStep', 'questAfterStep', 'weekday']
        .find(key => rules[key] && listOf(rules[key].value).length === 0);

    if (empty) {
        return 'Jeden z warunków nie ma wybranej wartości.';
    }

    if ((rules.dialogCounter && !rules.dialogCounter.value) || (rules.seasonalEvent && !rules.seasonalEvent.value)) {
        return 'Jeden z warunków nie ma wybranej wartości.';
    }

    return null;
};

type Connection = { exit: Exit; edge: DialogEdge; targetId: number };

export const connectionsOf = (nodes: DialogNode[]): Connection[] => nodes.flatMap(node =>
    exitsOf(node).flatMap(exit => exit.edges.flatMap(edge => (edge.node ? [{ exit, edge, targetId: edge.node.id }] : []))));

const stepCost = ({ exit, edge }: Connection): number =>
    1 + 10 * (Object.keys(asRules(exit.option?.rules)).length + ruleCount(edge));

const blockersOf = (exit: Exit, edge: DialogEdge): DialogEdge[] => {
    if (exit.kind === 'randomizer') {
        return [];
    }

    const ordered = orderTransitions(exit.edges);

    return ordered.slice(0, ordered.indexOf(edge));
};

/** Najprostsze drogi od początku rozmowy do wszystkich osiągalnych kwestii (najmniej warunków, potem najmniej kroków). */
export const findPaths = (nodes: DialogNode[]): Map<number, PathStep[]> => {
    const start = nodes.find(node => node.type === 'start');
    const paths = new Map<number, PathStep[]>();

    if (!start) {
        return paths;
    }

    const bySource = new Map<number, Connection[]>();
    connectionsOf(nodes).forEach((connection) => {
        const list = bySource.get(connection.exit.node.id) ?? [];
        list.push(connection);
        bySource.set(connection.exit.node.id, list);
    });

    const known = new Set(nodes.map(node => node.id));
    const cost = new Map([[start.id, 0]]);
    const previous = new Map<number, Connection>();
    const done = new Set<number>();

    while (true) {
        let current: number | null = null;
        cost.forEach((value, id) => {
            if (!done.has(id) && (current === null || value < cost.get(current)!)) {
                current = id;
            }
        });

        if (current === null) {
            break;
        }

        done.add(current);
        const base = cost.get(current)!;

        for (const connection of bySource.get(current) ?? []) {
            const next = base + stepCost(connection);

            if (known.has(connection.targetId) && next < (cost.get(connection.targetId) ?? Infinity)) {
                cost.set(connection.targetId, next);
                previous.set(connection.targetId, connection);
            }
        }
    }

    done.forEach((id) => {
        const steps: PathStep[] = [];
        let cursor = id;

        while (cursor !== start.id) {
            const connection = previous.get(cursor)!;
            steps.unshift({ exit: connection.exit, edge: connection.edge, blockers: blockersOf(connection.exit, connection.edge) });
            cursor = connection.exit.node.id;
        }

        paths.set(id, steps);
    });

    return paths;
};

export type PathSummary = { requires: Rules[]; takes: Rules[]; conflict: string | null };

export const summarizePath = (steps: PathStep[]): PathSummary => {
    const requires: Rules[] = [];
    const takes: Rules[] = [];
    const fixed: Rules = {};

    steps.flatMap(step => [asRules(step.exit.option?.rules), asRules(step.edge.rules)]).forEach((rules) => {
        Object.entries(rules).forEach(([key, rule]) => {
            const target = rule.consume ? takes : requires;

            if (rule.consume || !target.some(existing => same(existing[key]?.value, rule.value) && same(existing[key]?.value2, rule.value2) && existing[key])) {
                target.push({ [key]: rule });
            }

            const current = fixed[key];
            if (key === 'level' || key === 'timeAfter') {
                fixed[key] = !current || (rule.value as number | string) > (current.value as number | string) ? rule : current;
            } else if (key === 'levelBelow' || key === 'timeBefore') {
                fixed[key] = !current || (rule.value as number | string) < (current.value as number | string) ? rule : current;
            }
        });
    });

    return { requires, takes, conflict: contradiction(fixed) };
};

const itemNeeds = (rules: Rules): Map<number, number> => {
    const amounts = rules.items?.value2;

    return new Map(listOf(rules.items?.value).map((id, index) => [Number(id), Number(Array.isArray(amounts) ? amounts[index] ?? 1 : 1)]));
};

const exitLabel = (exit: Exit): string => {
    if (exit.kind === 'start') {
        return 'Początek rozmowy';
    }

    if (exit.kind === 'minigame') {
        return exit.handle === SUCCESS_HANDLE ? 'Wygrana w minigrze' : 'Przegrana w minigrze';
    }

    return exit.option ? `Odpowiedź „${shorten(exit.option.label, 48)}”` : nodeTitle(exit.node);
};

const consumes = (rules: Rules): boolean => Object.values(rules).some(rule => rule.consume);

const randomizerProblems = (exit: Exit): Problem[] => {
    const base = { nodeId: exit.node.id, severity: 'warn' as const };

    if (!exit.edges.length) {
        return [{ ...base, id: `random-empty-${exit.node.id}`, title: 'Losowanie bez wyników', text: 'Rozmowa zakończy się w tym miejscu bez komunikatu.' }];
    }

    const chance = (edge: DialogEdge): number => Number(asRules(edge.rules).percentageChance?.value ?? 0);
    const total = exit.edges.reduce((sum, edge) => sum + Math.max(0, chance(edge)), 0);
    const problems: Problem[] = [];

    if (total > 0 && total < 100) {
        problems.push({ ...base, id: `random-sum-${exit.node.id}`, title: `Wyniki losowania sumują się do ${total}%`, text: `W pozostałych ${100 - total}% przypadków okno rozmowy zamknie się bez komunikatu.`, fix: 'balance' });
    } else if (total > 100) {
        problems.push({ ...base, id: `random-sum-${exit.node.id}`, title: `Wyniki losowania sumują się do ${total}%`, text: 'Szanse powyżej 100% są ucinane, więc ostatnie wyniki wypadną rzadziej albo wcale.', fix: 'balance' });
    }

    if (total > 0) {
        exit.edges.filter(edge => chance(edge) <= 0).forEach(edge => problems.push({
            ...base, id: `random-zero-${edge.edge_id}`, edgeId: edge.edge_id, title: 'Wynik, który nigdy nie wypadnie', text: 'Inne wyniki mają ustawioną szansę, a ten nie, więc gra go pominie.',
        }));
    }

    exit.edges.filter(edge => Object.keys(asRules(edge.rules)).some(key => key !== 'percentageChance')).forEach(edge => problems.push({
        ...base, id: `random-rules-${edge.edge_id}`, edgeId: edge.edge_id, title: 'Losowanie pomija warunki', text: 'Przy losowaniu gra patrzy tylko na procentową szansę. Pozostałe warunki tego wyniku nie są sprawdzane.',
    }));

    return problems;
};

const transitionProblems = (exit: Exit): Problem[] => {
    const problems: Problem[] = [];
    const base = { nodeId: exit.node.id, optionId: exit.option?.id };
    const ordered = orderTransitions(exit.edges);
    const label = exitLabel(exit);

    if (ordered.length && !hasFallback(exit)) {
        const paid = consumes(asRules(exit.option?.rules));
        const start = exit.kind === 'start';
        problems.push({
            ...base,
            id: `gap-${exit.option?.id ?? exit.node.id}`,
            severity: paid ? 'error' : start ? 'info' : 'warn',
            title: paid ? 'Gracz zapłaci i rozmowa się urwie' : start ? 'NPC może nie odpowiedzieć' : 'Rozmowa może się urwać',
            text: `${label}: wszystkie przejścia mają warunki. Gdy gracz żadnego nie spełni, okno zamknie się bez komunikatu${paid ? ', a pobrane rzeczy przepadną' : ''}.`,
            fix: 'add-fallback',
        });
    }

    ordered.forEach((edge, index) => {
        const rules = asRules(edge.rules);
        const reason = contradiction(rules);

        if (reason) {
            problems.push({ ...base, id: `never-${edge.edge_id}`, edgeId: edge.edge_id, severity: 'error', title: 'Przejście, które nigdy nie zadziała', text: `${label}: ${reason}` });

            return;
        }

        const earlier = ordered.slice(0, index).find(other => !contradiction(asRules(other.rules)) && implies(rules, asRules(other.rules)));

        if (earlier) {
            const tie = ruleCount(earlier) === ruleCount(edge);
            problems.push({
                ...base, id: `shadow-${edge.edge_id}`, edgeId: edge.edge_id, severity: 'error', title: 'Martwe przejście', fix: 'delete-edge',
                text: `${label}: ${tie ? 'dwa przejścia mają takie same warunki, więc zadziała tylko jedno z nich.' : 'zawsze wygra inne przejście, sprawdzane wcześniej.'}`,
            });
        }
    });

    return problems;
};

const targetProblems = (exit: Exit, nodes: Map<number, DialogNode>): Problem[] => exit.edges.flatMap((edge) => {
    const target = edge.node ? nodes.get(edge.node.id) : undefined;
    const options = target?.type === 'special' ? target.data.options ?? [] : [];

    if (!options.length || !options.every(option => asRules(option.rules).items)) {
        return [];
    }

    const checked = new Map([...itemNeeds(asRules(exit.option?.rules)), ...itemNeeds(asRules(edge.rules))]);
    const paid = consumes(asRules(exit.option?.rules)) || consumes(asRules(edge.rules));
    const covered = options.some(option => [...itemNeeds(asRules(option.rules))].every(([id, amount]) => (checked.get(id) ?? 0) >= amount));

    return paid && !covered ? [{
        id: `stuck-${edge.edge_id}`, severity: 'error' as const, nodeId: exit.node.id, optionId: exit.option?.id, edgeId: edge.edge_id, title: 'Gracz zapłaci i utknie',
        text: `${exitLabel(exit)} coś zabiera, a każda dalsza odpowiedź wymaga przedmiotów, których wcześniej nikt nie sprawdza.`,
    }] : [];
});

const nodeProblems = (node: DialogNode): Problem[] => {
    const base = { nodeId: node.id };

    if (node.type === 'shop' && !node.data.shop) {
        return [{ ...base, id: `shop-${node.id}`, severity: 'error', title: 'Nie wybrano sklepu', text: 'Rozmowa skończy się tutaj, a sklep się nie otworzy.' }];
    }

    if (node.type === 'hotel' && !node.data.hotel) {
        return [{ ...base, id: `hotel-${node.id}`, severity: 'error', title: 'Nie wybrano hotelu', text: 'Rozmowa skończy się tutaj, a hotel się nie otworzy.' }];
    }

    if (node.type === 'teleportation' && !node.data.action_data?.teleportation?.mapId) {
        return [{ ...base, id: `teleport-${node.id}`, severity: 'error', title: 'Nie wybrano celu teleportu', text: 'Rozmowa skończy się tutaj, a gracz zostanie na miejscu.' }];
    }

    if (node.type === 'minigame') {
        return exitsOf(node).filter(exit => !exit.edges.length).map(exit => ({
            ...base, id: `minigame-${node.id}-${exit.handle}`, severity: 'warn', title: `${exitLabel(exit)} nie prowadzi dalej`, text: 'Po tym wyniku rozmowa się skończy.',
        }));
    }

    const problems: Problem[] = [];
    const options = node.type === 'special' ? node.data.options ?? [] : [];

    if (node.type === 'special' && !node.data.content?.trim()) {
        problems.push({ ...base, id: `empty-${node.id}`, severity: 'error', title: 'Kwestia bez treści', text: 'NPC nic tu nie mówi. Wpisz tekst kwestii.' });
    }

    options.forEach((option) => {
        const rules = asRules(option.rules);
        const reason = contradiction(rules);

        if (reason) {
            problems.push({ ...base, id: `hidden-${option.id}`, optionId: option.id, severity: 'error', title: 'Odpowiedź, której nikt nie zobaczy', text: `„${shorten(option.label, 48)}”: ${reason}` });
        }

        if (rules.messageContent) {
            problems.push({ ...base, id: `message-${option.id}`, optionId: option.id, severity: 'warn', title: 'Warunek bez działania', text: 'Treść odpowiedzi gra sprawdza tylko na przejściach. Przenieś ten warunek do przejścia.' });
        }
    });

    if (options.length && options.every(option => Object.keys(asRules(option.rules)).length)) {
        problems.push({ ...base, id: `options-${node.id}`, severity: 'info', title: 'Wszystkie odpowiedzi mają warunki', text: 'Gdy gracz żadnego nie spełni, zobaczy tylko „Koniec.”.' });
    }

    return problems;
};

export const findProblems = (nodes: DialogNode[], paths = findPaths(nodes)): Problem[] => {
    const byId = new Map(nodes.map(node => [node.id, node]));
    const severity = { error: 0, warn: 1, info: 2 };
    const problems = nodes.flatMap((node) => {
        const exits = exitsOf(node);
        const unreachable: Problem[] = node.type !== 'start' && !paths.has(node.id) ? [{
            id: `orphan-${node.id}`, severity: 'error', nodeId: node.id, title: 'Nie da się tu dojść', fix: 'delete-node',
            text: `Od początku rozmowy nie prowadzi żadna droga do: „${shorten(nodeTitle(node), 60)}”.`,
        }] : [];
        const start: Problem[] = node.type === 'start' && !(node.data.edges ?? []).length ? [{
            id: 'start-empty', severity: 'error', nodeId: node.id, title: 'Rozmowa się nie zacznie', text: 'Początek rozmowy nie prowadzi do żadnej kwestii.',
        }] : [];

        return [
            ...start,
            ...unreachable,
            ...nodeProblems(node),
            ...exits.flatMap(exit => (exit.kind === 'randomizer' ? randomizerProblems(exit) : [...transitionProblems(exit), ...targetProblems(exit, byId)])),
        ];
    });

    return problems.sort((left, right) => severity[left.severity] - severity[right.severity]);
};
