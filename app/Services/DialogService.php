<?php

namespace App\Services;

use App\Enums\MinigameOutcome;
use App\Enums\Profession;
use App\Http\Resources\DialogResource;
use App\Models\Dialog;
use App\Models\DialogEdge;
use App\Models\DialogNode;
use App\Models\DialogNodeOption;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Karlos3098\LaravelPrimevueTableService\Services\BaseService;
use Karlos3098\LaravelPrimevueTableService\Services\Columns\TableDropdownColumn;
use Karlos3098\LaravelPrimevueTableService\Services\Columns\TableDropdownOptions\TableDropdownOption;
use Karlos3098\LaravelPrimevueTableService\Services\Columns\TableTextColumn;
use Karlos3098\LaravelPrimevueTableService\Services\TableService;

class DialogService extends BaseService
{
    public function __construct(
        private readonly Dialog $dialogModel,
    ) {}

    public function getAll(): AnonymousResourceCollection
    {
        return $this->fetchData(
            DialogResource::class,
            $this->dialogModel->query()->withCount('npcs'),
            new TableService(
                columns: [
                    'integrity' => new TableDropdownColumn(placeholder: 'Analiza wymian', options: [
                        new TableDropdownOption('Z ostrzeżeniami', fn ($query) => app(DialogIntegrityService::class)->filter($query, false, 'issues')),
                        new TableDropdownOption('Nieprzeanalizowane', fn ($query) => app(DialogIntegrityService::class)->filter($query, false, 'pending')),
                        new TableDropdownOption('Analiza niepełna', fn ($query) => app(DialogIntegrityService::class)->filter($query, false, 'incomplete')),
                    ]),
                    'id' => new TableTextColumn(sortable: true),
                    'name' => new TableTextColumn(sortable: true),
                ],
                globalFilterColumns: ['name'],
            )
        );
    }

    public function addNode(Dialog $dialog, array $data)
    {
        $node = $dialog->nodes()->create($data);

        if (($data['type'] ?? 'special') === 'special') {
            $node->options()->create([
                'label' => 'Zakończ rozmowę',
            ]);
        }

        if (($data['type'] ?? 'special') === 'profession') {
            foreach (Profession::cases() as $profession) {
                $node->options()->create([
                    'label' => $profession->value,
                ]);
            }
        }

        if (($data['type'] ?? 'special') === 'minigame' && empty($node->action_data)) {
            $node->update([
                'action_data' => [
                    'minigame' => [
                        'type' => 'pipes',
                        'difficulty' => 1,
                    ],
                ],
            ]);
        }

        return $node->fresh();
    }

    public function addNodeFromJson(Dialog $dialog, array $data): DialogNode
    {
        return DB::transaction(function () use ($dialog, $data) {
            $nodePayload = $data['node'];
            $optionsPayload = $data['options'] ?? [];

            $node = $dialog->nodes()->create([
                'type' => $nodePayload['type'],
                'position' => $nodePayload['position'],
                'content' => $nodePayload['content'] ?? null,
                'action_data' => $nodePayload['action_data'] ?? null,
                'additional_actions' => $nodePayload['additional_actions'] ?? null,
            ]);

            $optionIds = [];
            foreach ($optionsPayload as $index => $optionPayload) {
                $option = $node->options()->create([
                    'label' => $optionPayload['label'],
                    'additional_action' => $optionPayload['additional_action'] ?? null,
                    'additional_actions' => $optionPayload['additional_actions'] ?? null,
                    'cooldown' => $optionPayload['cooldown'] ?? null,
                    'rules' => $optionPayload['rules'] ?? null,
                    'order' => $index,
                ]);
                if (isset($optionPayload['id'])) {
                    $optionIds[$optionPayload['id']] = $option->id;
                }
            }
            $this->remapAnswerTimeout($node, $optionIds);

            return $node->fresh();
        });
    }

    public function moveNode(DialogNode $dialogNode, array $data)
    {
        $dialogNode->update($data);
    }

    public function addEdge(Dialog $dialog, array $data)
    {

        $targetNode = $dialog->nodes()->find($data['targetNodeId']);

        $edge = $dialog
            ->edges()->make()
            ->targetNode()->associate($targetNode);

        if (! $data['sourceNodeIsInput']) {
            /**
             * @var DialogNode $sourceNode
             */
            $sourceNode = $dialog->nodes()->find($data['sourceNodeId']);
            if (! $sourceNode) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'message' => 'Nie znaleziono źródłowego węzła.',
                ]);
            }

            /**
             * @var DialogNodeOption $sourceOption
             */
            $sourceOption = $sourceNode->options()->find($data['sourceOptionId']);
            if (! $sourceOption) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'message' => 'Nie znaleziono źródłowej opcji połączenia.',
                ]);
            }

            if ($sourceNode->type === 'profession' && $sourceOption->edges()->count() >= 1) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'message' => 'Każda profesja może mieć tylko jedno połączenie.',
                ]);
            }

            //            if ($sourceOption->edges()->count() > 1)
            //            {
            //                throw \Illuminate\Validation\ValidationException::withMessages([
            //                    'message' => 'Opcja może mieć NA TEN MOMENT tylko 2 połączenia',
            //                ]);
            //            }

            $edge->sourceOption()->associate($sourceOption);
        } else {
            /**
             * @var DialogNode $sourceNode
             */
            $sourceNode = $dialog->nodes()->find($data['sourceNodeId']);
            if (! $sourceNode || ! in_array($sourceNode->type, ['start', 'randomizer', 'minigame'], true)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'message' => 'Wybrane źródło połączenia nie obsługuje bezpośrednich wyjść.',
                ]);
            }

            $sourceHandle = $data['sourceHandle'] ?? null;
            if ($sourceNode->type === 'minigame') {
                if (! in_array($sourceHandle, MinigameOutcome::valuesToList(), true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'message' => 'Minigra obsługuje tylko wyjścia sukces i porażka.',
                    ]);
                }

                if ($dialog->edges()
                    ->where('source_node_id', $sourceNode->id)
                    ->where('source_handle', $sourceHandle)
                    ->exists()) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'message' => 'To wyjście minigry ma już połączenie.',
                    ]);
                }
            }

            $edge->sourceNode()->associate($sourceNode);
            $edge->source_handle = $sourceHandle;
            //            if ($dialog->edges()->whereNull('source_option_id')->count() >= 1)
            //            {
            //                throw \Illuminate\Validation\ValidationException::withMessages([
            //                    'message' => 'Node wejściowy może mieć NA TEN MOMENT tylko jedno połączenie',
            //                ]);
            //            }

            //            if($targetNode->type != 'special')
            //            {
            //                throw \Illuminate\Validation\ValidationException::withMessages([
            //                    'message' => 'Node wejściowy może być połączony tylko z normalnymi dialogami (nie sklepami czy teleportacją)',
            //                ]);
            //            }
        }

        $edge->save();

        return $edge->fresh();
    }

    public function addOption(DialogNode $dialogNode)
    {
        if ($dialogNode->type === 'profession') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'label' => 'Węzeł profesji ma stały zestaw opcji.',
            ]);
        }

        $maxOrder = $dialogNode->options()->max('order');
        $newOrder = is_null($maxOrder) ? 0 : $maxOrder + 1;

        return $dialogNode->options()->create([
            'label' => 'Treść odpowiedzi',
            'order' => $newOrder,
        ]);
    }

    public function updateAction(Dialog $dialog, DialogNode $dialogNode, array $data): DialogNode
    {
        $dialogNode->update([
            'action_data' => $data,
        ]);

        return $dialogNode;
    }

    public function store(array $validated)
    {
        $dialog = Dialog::create([
            'name' => $validated['name'],
        ]);

        $defaultNode = $dialog->nodes()->create([
            'type' => 'start',
            'position' => [
                'x' => 0,
                'y' => 0,
            ],
        ]);

        $node = $dialog->nodes()->create([
            'position' => [
                'x' => 200,
                'y' => 100,
            ],
            'content' => 'Oto przykładowa kwestia dialogowa',
        ]);
        $node->options()->create(['label' => 'Zakończ rozmowę']);

        $dialog
            ->edges()->make()
            ->sourceNode()->associate($defaultNode)
            ->targetNode()->associate($node)
            ->save();

        return $dialog;
    }

    public function update(Dialog $dialog, array $validated)
    {
        $dialog->update([
            'name' => $validated['name'],
        ]);

        return $dialog;
    }

    public function destroy(Dialog $dialog): void
    {
        $dialog->getConnection()->transaction(function () use ($dialog): void {
            $dialog->npcs()->update([
                'dialog_id' => null,
                'auto_start_dialog' => false,
            ]);

            $dialog->edges()->delete();

            $dialog->nodes()
                ->with('options')
                ->get()
                ->each(function (DialogNode $dialogNode): void {
                    $dialogNode->options()->delete();
                    $dialogNode->delete();
                });

            $dialog->delete();
        });
    }

    public function updateNode(Dialog $dialog, DialogNode $dialogNode, array $validated)
    {
        $dialogNode->update($validated);
    }

    public function updateOption(Dialog $dialog, DialogNode $dialogNode, DialogNodeOption $dialogNodeOption, mixed $validated): DialogNodeOption
    {
        if (! $dialogNode->dialog()->is($dialog) || ! $dialogNodeOption->node()->is($dialogNode)) {
            abort(404);
        }

        $dialogNodeOption->update($validated);

        $edgesData = $validated['edges'] ?? [];
        //        dump($edgesData, $dialogNodeOption->edges->pluck('id'));
        foreach ($edgesData as $edgeData) {
            $foundEdge = $dialogNodeOption->edges->where('id', $edgeData['edge_id'])->first();
            if (! $foundEdge) {
                continue;
            }

            $foundEdge->update(['rules' => $edgeData['rules']]);
        }

        return $dialogNodeOption;
    }

    public function destroyOption(Dialog $dialog, DialogNode $dialogNode, DialogNodeOption $dialogNodeOption)
    {
        if (! $dialogNodeOption->node()->is($dialogNode)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'message' => 'Błąd niespodzianka :)',
            ]);
        }

        if ($dialogNode->type === 'profession') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'label' => 'Węzeł profesji ma stały zestaw opcji. Możesz usunąć połączenie wyjścia.',
            ]);
        }

        if ($dialogNode->options()->count() <= 1) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'message' => 'Nie możesz usunąć jedynej opcji dialogowej',
            ]);
        }

        if (data_get($dialogNode->action_data, 'answerTimeout.action') === 'SELECT_OPTION' &&
            (int) data_get($dialogNode->action_data, 'answerTimeout.optionId') === $dialogNodeOption->id) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'message' => 'Najpierw zmień odpowiedź wybraną dla limitu czasu.',
            ]);
        }

        $dialogNodeOption->edges()->delete();
        $dialogNodeOption->delete();
    }

    public function destroyNode(Dialog $dialog, DialogNode $dialogNode)
    {
        if (! $dialogNode->dialog()->is($dialog)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'message' => 'Błąd niespodzianka :)',
            ]);
        }

        if ($dialogNode->type == 'start') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'message' => 'Nie możesz usunąć startowej kwesti dialogowej',
            ]);
        }

        if ($dialogNode->type == 'special' && $dialog->nodes()->where('type', 'special')->count() <= 1) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'message' => 'Nie możesz usunąć jedynej kwesti dialogowej',
            ]);
        }

        // First delete all edges associated with each option
        foreach ($dialogNode->options as $option) {
            $option->edges()->delete();
        }

        $dialogNode->directOutputEdges()->delete();

        // Then delete the options
        $dialogNode->options()->delete();

        $dialogNode->sourceEdges()->delete();

        // Finally delete the node itself
        $dialogNode->delete();
    }

    public function destroyEdge(Dialog $dialog, \App\Models\DialogEdge $dialogEdge)
    {
        if (! $dialogEdge->sourceDialog()->is($dialog)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'message' => 'Błąd niespodzianka :)',
            ]);
        }

        if ($dialogEdge->source_option_id === null) {
            $startNodeId = $dialog->nodes()->where('type', 'start')->value('id');

            if (
                $startNodeId &&
                (
                    (int) $dialogEdge->source_node_id === (int) $startNodeId ||
                    $dialogEdge->source_node_id === null
                ) &&
                $dialog->edges()
                    ->whereNull('source_option_id')
                    ->where(function ($query) use ($startNodeId) {
                        $query->where('source_node_id', $startNodeId)
                            ->orWhereNull('source_node_id');
                    })
                    ->count() <= 1
            ) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'message' => 'Nie możesz usunąć jedynego połączenia ze startowym dialogiem',
                ]);
            }
        }

        $dialogEdge->delete();
    }

    /**
     * Zmienia cel przejścia, zachowując jego reguły i pobierane koszty.
     */
    public function retargetEdge(Dialog $dialog, DialogEdge $dialogEdge, int $targetNodeId): DialogEdge
    {
        abort_unless($dialogEdge->sourceDialog()->is($dialog), 404);

        $dialogEdge->targetNode()->associate($dialog->nodes()->findOrFail($targetNodeId));
        $dialogEdge->save();

        return $dialogEdge;
    }

    public function assignShop(Dialog $dialog, DialogNode $dialogNode, int $shopId)
    {
        if ($dialogNode->type != 'shop') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'message' => 'Sklep może zostac podpięty wyłącznie do kwesti dialogowej typu "sklep"',
            ]);
        }

        $dialogNode->shop_id = $shopId;
        $dialogNode->save();

        return $dialogNode;
    }

    public function assignHotel(Dialog $dialog, DialogNode $dialogNode, int $hotelId): DialogNode
    {
        if ($dialogNode->type != 'hotel') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'message' => 'Hotel może zostać podpięty wyłącznie do kwestii dialogowej typu "hotel".',
            ]);
        }

        $dialogNode->hotel_id = $hotelId;
        $dialogNode->save();

        return $dialogNode;
    }

    public function search(string $query = '')
    {
        return $this->dialogModel->where('name', 'like', '%'.$query.'%')->limit(10)->get();
    }

    public function updateStartNodeEdges(Dialog $dialog, DialogNode $dialogNode, array $validated)
    {
        if ($dialogNode->type !== 'start' && $dialogNode->type !== 'randomizer' && $dialogNode->type !== 'minigame') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'message' => 'Tylko węzeł startowy, losowania lub minigry może mieć reguły przejścia do kolejnych dialogów.',
            ]);
        }

        $edgesData = $validated['edges'];
        $edges = $dialogNode->getEdges();

        foreach ($edgesData as $edgeData) {
            $foundEdge = $edges->where('id', $edgeData['edge_id'])->first();
            if (! $foundEdge) {
                continue;
            }

            $foundEdge->update(['rules' => $edgeData['rules']]);
        }

        return $dialogNode;
    }

    /**
     * Copy a dialog node with its options and connections
     *
     * @return DialogNode The newly created node
     */
    public function copyNode(Dialog $dialog, DialogNode $dialogNode)
    {
        // Create a new node with the same properties as the original
        $newNode = $dialog->nodes()->create([
            'type' => $dialogNode->type,
            'content' => $dialogNode->content,
            'position' => [
                'x' => $dialogNode->position['x'] + 50, // Offset slightly to make it visible
                'y' => $dialogNode->position['y'] + 50,
            ],
            'action_data' => $dialogNode->action_data,
            'additional_actions' => $dialogNode->additional_actions,
            'shop_id' => $dialogNode->shop_id,
            'hotel_id' => $dialogNode->hotel_id,
        ]);

        // Copy all options
        $optionIds = [];
        foreach ($dialogNode->options as $option) {
            $newOption = $newNode->options()->create([
                'label' => $option->label,
                'additional_action' => $option->additional_action,
                'additional_actions' => $option->additional_actions,
                'rules' => $option->rules,
            ]);

            $optionIds[$option->id] = $newOption->id;

            // Copy all edges from this option
            foreach ($option->edges as $edge) {
                $newEdge = $dialog->edges()->make();
                $newEdge->sourceOption()->associate($newOption);
                $newEdge->targetNode()->associate($edge->targetNode);
                $newEdge->rules = $edge->rules;
                $newEdge->save();
            }
        }

        $this->remapAnswerTimeout($newNode, $optionIds);

        if (in_array($dialogNode->type, ['start', 'randomizer', 'minigame'], true)) {
            $directEdges = $dialogNode->getEdges();
            foreach ($directEdges as $edge) {
                $newEdge = $dialog->edges()->make();
                $newEdge->sourceNode()->associate($newNode);
                $newEdge->targetNode()->associate($edge->targetNode);
                $newEdge->source_handle = $edge->source_handle;
                $newEdge->rules = $edge->rules;
                $newEdge->save();
            }
        }

        return $newNode->fresh(['options.edges.targetNode']);
    }

    /** @param array<int, int> $optionIds */
    private function remapAnswerTimeout(DialogNode $node, array $optionIds): void
    {
        $actionData = $node->action_data;
        if (data_get($actionData, 'answerTimeout.action') !== 'SELECT_OPTION') {
            return;
        }

        $oldOptionId = data_get($actionData, 'answerTimeout.optionId');
        $actionData['answerTimeout']['optionId'] = $optionIds[$oldOptionId] ?? null;
        $node->update(['action_data' => $actionData]);
    }

    /**
     * Copy an entire dialog with all its nodes, options, and connections
     *
     * @param  Dialog  $dialog  The dialog to copy
     * @return Dialog The newly created dialog
     */
    public function copyDialog(Dialog $dialog)
    {
        // Create a new dialog with the same name + " - kopia"
        $newDialog = Dialog::create([
            'name' => $dialog->name.' - kopia',
        ]);

        // Load all nodes with their options and edges
        $dialog->load([
            'nodes' => function ($query) {
                $query->with(['options' => function ($query) {
                    $query->with(['edges' => function ($query) {
                        $query->with('targetNode');
                    }]);
                }]);
            },
            'edges' => function ($query) {
                $query->whereNull('source_option_id')->with('targetNode');
            },
        ]);

        // Map of original node IDs to new node IDs
        $nodeMap = [];
        // Map of original option IDs to new options
        $optionMap = [];

        // First pass: Create all nodes without connections
        foreach ($dialog->nodes as $node) {
            $newNode = $newDialog->nodes()->create([
                'type' => $node->type,
                'content' => $node->content,
                'position' => $node->position,
                'action_data' => $node->action_data,
                'additional_actions' => $node->additional_actions,
                'shop_id' => $node->shop_id,
                'hotel_id' => $node->hotel_id,
            ]);

            $nodeMap[$node->id] = $newNode->id;

            // Copy all options without edges
            foreach ($node->options as $option) {
                $newOption = $newNode->options()->create([
                    'label' => $option->label,
                    'additional_action' => $option->additional_action,
                    'additional_actions' => $option->additional_actions,
                    'rules' => $option->rules,
                ]);

                // Store the mapping of original option ID to new option
                $optionMap[$option->id] = $newOption;
            }
            $this->remapAnswerTimeout($newNode, array_map(fn (DialogNodeOption $option): int => $option->id, $optionMap));
        }

        // Second pass: Create all edges with correct connections
        foreach ($dialog->nodes as $node) {
            foreach ($node->options as $option) {
                $newOption = $optionMap[$option->id];

                foreach ($option->edges as $edge) {
                    // Find the target node in the new dialog
                    $targetNodeId = $nodeMap[$edge->target_node_id] ?? null;

                    if ($targetNodeId) {
                        $newEdge = $newDialog->edges()->make();
                        $newEdge->sourceOption()->associate($newOption);
                        $newEdge->targetNode()->associate($targetNodeId);
                        $newEdge->rules = $edge->rules;
                        $newEdge->save();
                    }
                }
            }
        }

        foreach ($dialog->edges as $edge) {
            $legacyStartSourceNodeId = null;
            if ($edge->source_node_id === null) {
                $legacyStartSourceNodeId = $dialog->nodes->firstWhere('type', 'start')?->id;
            }

            $sourceNodeId = $edge->source_node_id
                ? ($nodeMap[$edge->source_node_id] ?? null)
                : ($legacyStartSourceNodeId ? ($nodeMap[$legacyStartSourceNodeId] ?? null) : null);
            $targetNodeId = $nodeMap[$edge->target_node_id] ?? null;

            if (! $sourceNodeId || ! $targetNodeId) {
                continue;
            }

            $newEdge = $newDialog->edges()->make();
            $newEdge->source_node_id = $sourceNodeId;
            $newEdge->target_node_id = $targetNodeId;
            $newEdge->source_handle = $edge->source_handle;
            $newEdge->rules = $edge->rules;
            $newEdge->save();
        }

        return $newDialog->fresh(['nodes.options.edges.targetNode']);
    }
}
