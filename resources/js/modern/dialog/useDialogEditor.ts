import { computed, inject, reactive, ref, shallowRef, type InjectionKey } from 'vue';
import axios from 'axios';
import { route } from 'ziggy-js';
import { useToast } from 'primevue/usetoast';
import { useConfirm } from 'primevue/useconfirm';
import { useQuestStepSelection } from '@/Pages/Dialog/Composables/useQuestStepSelection';
import { asRules, exitsOf, findPaths, findProblems, type DialogEdge, type DialogNode, type DialogOption, type Exit, type Problem, type Rules } from './flow';
import { emptyReferences, incompleteRules, type DialogReferences } from './rules';
import { createCharacter, startConversation, type Conversation, type SimulationContext } from './simulator';

export type Selection = { nodeId: number; optionId?: number; edgeId?: number };
export type PendingDraft = { isDirty: () => boolean; save: () => Promise<boolean> };
export type EdgeRules = { edge_id: number; rules: Rules };
export type NodeSize = { width: number; height: number };
type Position = { x: number; y: number };
type LookupItem = { id: number; name: string };

/** Kopiuje też obiekty reaktywne Vue, których structuredClone nie przyjmuje. */
export const clone = <T>(value: T): T => JSON.parse(JSON.stringify(value));

const lookupRoutes = { counters: 'web-api.dialog-counters.index', events: 'web-api.seasonal-events.index' } as const;

/** Stan otwartego dialogu i wszystkie zapisy. Plansza, panele i próba rozmowy czytają z jednego miejsca. */
export const createDialogEditor = (dialogId: number, initialNodes: DialogNode[], professionLabels: Record<string, string>) => {
    const toast = useToast();
    const confirm = useConfirm();
    const quests = useQuestStepSelection();

    const nodes = ref<DialogNode[]>(clone(initialNodes));
    const references = ref<DialogReferences>(emptyReferences());
    const selection = ref<Selection | null>(null);
    const routeTo = ref<number | null>(null);
    const mode = ref<'edit' | 'test'>('edit');
    const busy = ref(0);
    const conversation = shallowRef<Conversation | null>(null);
    const character = reactive(createCharacter());
    const lookups = reactive<{ counters: LookupItem[]; events: LookupItem[] }>({ counters: [], events: [] });
    const focusRequest = shallowRef<number[] | null>(null);
    let pending: PendingDraft | null = null;

    const nodesById = computed(() => new Map(nodes.value.map(node => [node.id, node])));
    const paths = computed(() => findPaths(nodes.value));
    const problems = computed<Problem[]>(() => findProblems(nodes.value, paths.value));
    const problemNodes = computed(() => new Set(problems.value.filter(problem => problem.severity !== 'info').map(problem => problem.nodeId)));

    const highlighted = computed<{ nodes: Set<number>; edges: Set<number> }>(() => {
        if (mode.value === 'test') {
            return { nodes: new Set(conversation.value?.visited), edges: new Set(conversation.value?.edges) };
        }

        const steps = routeTo.value ? paths.value.get(routeTo.value) ?? [] : [];

        return {
            nodes: new Set(steps.length ? [...steps.map(step => step.exit.node.id), routeTo.value!] : []),
            edges: new Set(steps.map(step => step.edge.edge_id)),
        };
    });

    const allEdges = computed(() => nodes.value.flatMap(node => exitsOf(node).flatMap(exit => exit.edges.map(edge => ({ exit, edge })))));
    const findEdge = (edgeId: number) => allEdges.value.find(item => item.edge.edge_id === edgeId);
    const findOption = (nodeId: number, optionId?: number): DialogOption | undefined => nodesById.value.get(nodeId)?.data.options?.find(option => option.id === optionId);

    const attempt = async <T>(action: () => Promise<T>, fallback: string): Promise<T | null> => {
        busy.value++;

        try {
            return await action();
        } catch (error) {
            const response = axios.isAxiosError(error) ? error.response?.data : null;
            const details = response?.errors ? Object.values(response.errors).flat().join('\n') : response?.message;
            toast.add({ severity: 'error', summary: 'Nie udało się', detail: details || fallback, life: 8000 });

            return null;
        } finally {
            busy.value--;
        }
    };

    const loadReferences = async (): Promise<void> => {
        const { data } = await axios.get<DialogReferences>(route('dialogs.references', { dialog: dialogId }));
        references.value = data;
    };

    const refreshReferences = (): void => {
        void attempt(loadReferences, 'Nie udało się pobrać nazw do warunków.');
    };

    const loadLookup = async (kind: keyof typeof lookupRoutes): Promise<void> => {
        if (!lookups[kind].length) {
            const result = await attempt(() => axios.get<LookupItem[]>(route(lookupRoutes[kind])), 'Nie udało się pobrać listy.');
            lookups[kind] = result?.data ?? [];
        }
    };

    let questsRequested = false;
    const loadQuests = (): void => {
        if (!questsRequested) {
            questsRequested = true;
            void quests.loadQuests({ withSteps: true });
        }
    };

    const setPending = (draft: PendingDraft | null): void => {
        pending = draft;
    };

    const hasUnsavedChanges = (): boolean => pending?.isDirty() ?? false;

    /** Wykonuje krok dopiero po decyzji, co zrobić z niezapisanymi zmianami w panelu. */
    const guard = (next: () => void): void => {
        if (!hasUnsavedChanges()) {
            next();

            return;
        }

        confirm.require({
            group: 'dialog-editor',
            header: 'Niezapisane zmiany',
            message: 'Zmiany w panelu po prawej nie są jeszcze zapisane. Zapisać je przed przejściem dalej?',
            icon: 'pi pi-exclamation-triangle',
            acceptProps: { label: 'Zapisz' },
            rejectProps: { label: 'Odrzuć zmiany', severity: 'secondary' },
            accept: async () => {
                if (await pending?.save()) {
                    next();
                }
            },
            reject: next,
        });
    };

    const applySelection = (next: Selection | null, focus = false): void => {
        selection.value = next;

        if (focus && next) {
            focusRequest.value = [next.nodeId];
        }
    };

    const select = (next: Selection | null, focus = false): void => {
        const current = selection.value;

        if (current?.nodeId === next?.nodeId && current?.optionId === next?.optionId) {
            applySelection(next, focus);

            return;
        }

        guard(() => applySelection(next, focus));
    };

    const showRoute = (nodeId: number | null): void => {
        routeTo.value = nodeId;
        focusRequest.value = nodeId ? [...highlighted.value.nodes] : null;
    };

    const targetOf = (nodeId: number): DialogEdge['node'] => {
        const node = nodesById.value.get(nodeId)!;

        return { id: node.id, type: node.type, content: node.data.content ?? null };
    };

    const edgeListOf = (exit: Pick<Exit, 'node' | 'option'>): DialogEdge[] => {
        const node = nodesById.value.get(exit.node.id)!;

        if (exit.option) {
            return node.data.options!.find(option => option.id === exit.option!.id)!.edges;
        }

        return (node.data.edges ??= []);
    };

    const addNode = async (type: string, position: Position): Promise<DialogNode | null> => {
        const result = await attempt(() => axios.post<{ node: DialogNode }>(route('dialogs.nodes.store', { dialog: dialogId }), {
            type: type === 'special' ? undefined : type,
            position: { x: Math.round(position.x), y: Math.round(position.y) },
        }), 'Nie udało się dodać kwestii.');

        if (!result) {
            return null;
        }

        nodes.value.push(result.data.node);

        return nodesById.value.get(result.data.node.id)!;
    };

    const addEdge = async (exit: Pick<Exit, 'node' | 'option' | 'handle'>, targetId: number): Promise<number | null> => {
        const result = await attempt(() => axios.post<{ edge: { id: string } }>(route('dialogs.edges.store', { dialog: dialogId }), {
            sourceNodeIsInput: !exit.option,
            sourceNodeId: exit.node.id,
            sourceOptionId: exit.option?.id ?? null,
            targetNodeId: targetId,
            sourceHandle: exit.option ? null : exit.handle ?? 'source-source-1',
        }), 'Nie udało się dodać przejścia.');

        if (!result) {
            return null;
        }

        const edgeId = Number(result.data.edge.id);
        edgeListOf(exit).push({ edge_id: edgeId, source_handle: exit.option ? null : exit.handle ?? 'source-source-1', node: targetOf(targetId), rules: {} });

        return edgeId;
    };

    /** Nowa kwestia razem z przejściem do niej. Bez miejsca trafia obok kwestii źródłowej, pod jej innymi celami. */
    const addConnectedNode = async (exit: Pick<Exit, 'node' | 'option' | 'handle'>, position?: Position): Promise<void> => {
        const source = nodesById.value.get(exit.node.id)!;
        const x = source.position.x + 560;
        const column = nodes.value.filter(node => Math.abs(node.position.x - x) < 340 && node.position.y >= source.position.y - 200).map(node => node.position.y);
        const node = await addNode('special', position ?? { x, y: column.length ? Math.max(...column) + 420 : source.position.y });

        if (node && await addEdge(exit, node.id)) {
            select({ nodeId: node.id }, !position);
        }
    };

    const retargetEdge = async (edgeId: number, targetId: number): Promise<void> => {
        const found = findEdge(edgeId);

        if (!found || found.edge.node?.id === targetId) {
            return;
        }

        if (await attempt(() => axios.patch(route('dialogs.edges.retarget', { dialog: dialogId, dialogEdge: edgeId }), { targetNodeId: targetId }), 'Nie udało się zmienić celu przejścia.')) {
            found.edge.node = targetOf(targetId);
        }
    };

    const removeEdge = async (edgeId: number): Promise<void> => {
        const found = findEdge(edgeId);

        if (found && await attempt(() => axios.delete(route('dialogs.edges.destroy', { dialog: dialogId, dialogEdge: edgeId })), 'Nie udało się usunąć przejścia.')) {
            const list = edgeListOf(found.exit);
            list.splice(list.findIndex(edge => edge.edge_id === edgeId), 1);

            if (selection.value?.edgeId === edgeId) {
                selection.value = { ...selection.value, edgeId: undefined };
            }
        }
    };

    const confirmRemoval = (message: string, accept: () => void): void => {
        confirm.require({
            group: 'dialog-editor', header: 'Potwierdź usunięcie', message, icon: 'pi pi-exclamation-triangle', accept,
            acceptProps: { label: 'Usuń', severity: 'danger' }, rejectProps: { label: 'Anuluj', severity: 'secondary' },
        });
    };

    const removeNode = (nodeId: number): void => confirmRemoval('Usunąć tę kwestię razem z jej odpowiedziami i prowadzącymi do niej przejściami?', async () => {
        if (!await attempt(() => axios.delete(route('dialogs.nodes.destroy', { dialog: dialogId, dialogNode: nodeId })), 'Nie udało się usunąć kwestii.')) {
            return;
        }

        nodes.value = nodes.value.filter(node => node.id !== nodeId);
        nodes.value.flatMap(exitsOf).forEach((exit) => {
            const list = edgeListOf(exit);
            list.splice(0, list.length, ...list.filter(edge => edge.node?.id !== nodeId));
        });
        selection.value = selection.value?.nodeId === nodeId ? null : selection.value;
        routeTo.value = null;
    });

    const copyNode = async (nodeId: number): Promise<void> => {
        const result = await attempt(() => axios.post<{ node: DialogNode }>(route('dialogs.nodes.copy', { dialog: dialogId, dialogNode: nodeId })), 'Nie udało się skopiować kwestii.');

        if (result) {
            nodes.value.push(result.data.node);
            select({ nodeId: result.data.node.id });
        }
    };

    const moveNode = (nodeId: number, position: Position): void => {
        const node = nodesById.value.get(nodeId);

        if (node) {
            node.position = { ...position };
            void attempt(() => axios.post(route('dialogs.nodes.move', { dialog: dialogId, dialogNode: nodeId }), { position }), 'Nie udało się zapisać położenia kwestii.');
        }
    };

    const arrangeNodes = async (sizes: Record<number, NodeSize>): Promise<boolean> => {
        const result = await attempt(() => axios.post<{ positions: Record<string, Position> }>(route('dialogs.layout-nodes', { dialog: dialogId }), { sizes }), 'Nie udało się poukładać kwestii.');

        nodes.value.forEach((node) => {
            node.position = result?.data.positions[node.id] ?? node.position;
        });

        return result !== null;
    };

    const importNode = async (payload: unknown): Promise<boolean> => {
        const result = await attempt(() => axios.post<{ node: DialogNode }>(route('dialogs.nodes.import-json', { dialog: dialogId }), payload as object), 'Nie udało się dodać kwestii z JSON.');

        if (result) {
            nodes.value.push(result.data.node);
            select({ nodeId: result.data.node.id }, true);
            refreshReferences();
        }

        return result !== null;
    };

    const addOption = async (nodeId: number): Promise<void> => {
        const result = await attempt(() => axios.post<{ option: DialogOption }>(route('dialogs.nodes.options.store', { dialog: dialogId, dialogNode: nodeId })), 'Nie udało się dodać odpowiedzi.');

        if (result) {
            const option = { ...result.data.option, edges: result.data.option.edges ?? [] };
            nodesById.value.get(nodeId)!.data.options!.push(option);
            applySelection({ nodeId, optionId: option.id });
        }
    };

    const rulesComplete = (list: Rules[]): boolean => {
        const problem = list.map(incompleteRules).find(Boolean);

        if (problem) {
            toast.add({ severity: 'warn', summary: 'Brakuje danych', detail: problem, life: 6000 });
        }

        return !problem;
    };

    const saveOption = async (nodeId: number, optionId: number, payload: { rules: Rules; edges: EdgeRules[]; [key: string]: unknown }): Promise<boolean> => {
        if (!rulesComplete([payload.rules, ...payload.edges.map(edge => edge.rules)])) {
            return false;
        }

        const result = await attempt(() => axios.patch<DialogOption>(route('dialogs.nodes.options.update', { dialog: dialogId, dialogNode: nodeId, dialogNodeOption: optionId }), payload), 'Nie udało się zapisać odpowiedzi.');
        const option = findOption(nodeId, optionId);

        if (result && option) {
            Object.assign(option, result.data);
            refreshReferences();
        }

        return result !== null;
    };

    const removeOption = (nodeId: number, optionId: number): void => confirmRemoval('Usunąć tę odpowiedź razem z jej przejściami?', async () => {
        if (await attempt(() => axios.delete(route('dialogs.nodes.options.destroy', { dialog: dialogId, dialogNode: nodeId, dialogNodeOption: optionId })), 'Nie udało się usunąć odpowiedzi.')) {
            const data = nodesById.value.get(nodeId)!.data;
            data.options = data.options!.filter(option => option.id !== optionId);
            applySelection({ nodeId });
        }
    });

    const reorderOptions = async (nodeId: number, ids: number[]): Promise<void> => {
        if (await attempt(() => axios.post(route('dialogs.nodes.options.order', { dialog: dialogId, dialogNode: nodeId }), { ids }), 'Nie udało się zmienić kolejności.')) {
            nodesById.value.get(nodeId)!.data.options!.forEach((option) => {
                option.order = ids.indexOf(option.id);
            });
        }
    };

    const saveTransitions = async (nodeId: number, edges: EdgeRules[]): Promise<boolean> => {
        if (!rulesComplete(edges.map(edge => edge.rules))) {
            return false;
        }

        const result = !edges.length || await attempt(() => axios.patch(route('dialogs.nodes.start-edges.update', { dialog: dialogId, dialogNode: nodeId }), { edges }), 'Nie udało się zapisać przejść.');

        if (result) {
            const rules = new Map(edges.map(edge => [edge.edge_id, edge.rules]));
            nodesById.value.get(nodeId)!.data.edges?.forEach((edge) => {
                edge.rules = clone(rules.get(edge.edge_id) ?? asRules(edge.rules));
            });
            refreshReferences();
        }

        return Boolean(result);
    };

    const applyNodeData = (nodeId: number, data: Partial<DialogNode['data']>): void => {
        Object.assign(nodesById.value.get(nodeId)!.data, data);
        refreshReferences();
    };

    const saveNode = async (nodeId: number, payload: Partial<DialogNode['data']>): Promise<boolean> => {
        const result = await attempt(() => axios.patch(route('dialogs.nodes.update', { dialog: dialogId, dialogNode: nodeId }), payload), 'Nie udało się zapisać kwestii.');

        if (result) {
            applyNodeData(nodeId, payload);
        }

        return result !== null;
    };

    const saveNodeTarget = async (nodeId: number, kind: 'shop' | 'hotel' | 'action', payload: Record<string, unknown>): Promise<boolean> => {
        const method = kind === 'action' ? 'patch' : 'put';
        const name = kind === 'action' ? 'dialogs.nodes.action.update' : `dialogs.nodes.${kind}.assign`;
        const result = await attempt(() => axios[method]<{ dialogNode: DialogNode }>(route(name, { dialog: dialogId, dialogNode: nodeId }), payload), 'Nie udało się zapisać kwestii.');

        if (result) {
            applyNodeData(nodeId, result.data.dialogNode.data);
        }

        return result !== null;
    };

    const balanceRandomizer = (nodeId: number): Promise<boolean> => {
        const edges = nodesById.value.get(nodeId)!.data.edges ?? [];
        const share = Math.floor(100 / edges.length);

        return saveTransitions(nodeId, edges.map((edge, index) => ({
            edge_id: edge.edge_id,
            rules: { ...asRules(edge.rules), percentageChance: { value: index ? share : 100 - share * (edges.length - 1), consume: false } },
        })));
    };

    const fixProblem = (problem: Problem): void => guard(() => {
        const exit = exitsOf(nodesById.value.get(problem.nodeId)!).find(item => item.option?.id === problem.optionId);

        if (problem.fix === 'add-fallback' && exit) {
            void addConnectedNode(exit);
        } else if (problem.fix === 'delete-node') {
            removeNode(problem.nodeId);
        } else if (problem.fix === 'delete-edge' && problem.edgeId) {
            const edgeId = problem.edgeId;
            confirmRemoval('Usunąć przejście, które nigdy nie zadziała?', () => void removeEdge(edgeId));
        } else if (problem.fix === 'balance') {
            void balanceRandomizer(problem.nodeId);
        }
    });

    const simulation = computed<SimulationContext>(() => ({
        nodes: nodes.value,
        stepQuests: Object.fromEntries(Object.entries(references.value.steps).map(([id, step]) => [Number(id), step.quest_id])),
        random: Math.random,
    }));

    const setConversation = (next: Conversation): void => {
        conversation.value = next;
        focusRequest.value = next.visited.slice(-2);
    };

    const startedWith = ref('');
    const restartConversation = (): void => {
        startedWith.value = JSON.stringify(character);
        setConversation(startConversation(clone(character), simulation.value));
    };

    const setMode = (next: 'edit' | 'test'): void => guard(() => {
        mode.value = next;
        routeTo.value = null;

        if (next === 'test') {
            restartConversation();
        }
    });

    return {
        dialogId, professionLabels, nodes, nodesById, references, selection, routeTo, mode, busy, conversation, startedWith, character, lookups, focusRequest, quests, paths, problems, problemNodes, highlighted, allEdges, simulation,
        findEdge, findOption, loadReferences: refreshReferences, loadLookup, loadQuests, setPending, hasUnsavedChanges, guard, select, showRoute, addNode, addEdge, addConnectedNode, retargetEdge, removeEdge, confirmRemoval, removeNode, copyNode, moveNode,
        arrangeNodes, importNode, addOption, saveOption, removeOption, reorderOptions, saveTransitions, saveNode, applyNodeData, saveNodeTarget, balanceRandomizer, fixProblem, setConversation, restartConversation, setMode,
    };
};

export type DialogEditor = ReturnType<typeof createDialogEditor>;

export const dialogEditorKey: InjectionKey<DialogEditor> = Symbol('dialog-editor');

export const useDialogEditor = (): DialogEditor => {
    const editor = inject(dialogEditorKey);

    if (!editor) {
        throw new Error('Dialog editor is not available.');
    }

    return editor;
};
