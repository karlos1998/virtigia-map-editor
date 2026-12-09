<?php

namespace App\Mcp\Tools\Virtigia;

use App\Models\QuestRepairPlan;
use App\Services\Mcp\McpWorldService;
use App\Services\QuestSafety\RepairWorkflow;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Read a world-scoped quest repair plan, selected groups, before/after simulation, approval status and history. Does not approve or apply anything.')]
#[IsReadOnly]
class GetQuestRepairPlanTool extends VirtigiaTool
{
    protected string $name = 'get_quest_repair_plan';

    public function __construct(private readonly McpWorldService $worlds, private readonly RepairWorkflow $workflow) {}

    public function handle(Request $request): ResponseFactory
    {
        $data = $request->validate(['world' => ['nullable', 'string'], 'plan_id' => ['required', 'integer', 'min:1']]);
        $world = $this->worlds->use($data['world'] ?? null);
        $plan = QuestRepairPlan::query()->where('world', $world)->findOrFail($data['plan_id']);
        $this->workflow->authorize($request->user(), $plan);
        $history = DB::table('quest_repair_plan_events')->where('plan_id', $plan->id)->orderBy('id')->get()->map(fn ($event) => [...(array) $event, 'payload' => json_decode($event->payload, true, flags: JSON_THROW_ON_ERROR)])->all();

        return Response::structured(['plan' => $plan->toArray(), 'history' => $history]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['world' => $schema->string()->description('World slug. Defaults to retro.'), 'plan_id' => $schema->integer()->min(1)->required()];
    }
}
