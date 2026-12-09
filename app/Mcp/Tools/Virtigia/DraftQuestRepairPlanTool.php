<?php

namespace App\Mcp\Tools\Virtigia;

use App\Models\QuestRepairPlan;
use App\Services\Mcp\McpWorldService;
use App\Services\QuestSafety\RepairWorkflow;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Create or revise a quest repair plan without changing world content. Start from an exact safety issue_id. Groups have stable id, title, rationale, risks, depends_on, exclusive_with, manual_instructions, expected_effect and operations. A group is indivisible; selection of dependent groups is validated. Simulation currently supports only patch_dialog with nodes/options/edges (no deletions). Read get_dialog_capabilities and get_dialog_graph first. Unsupported map/engine changes must be manual instructions with empty operations. Do not invent missing dialog text or coordinates. Review, simulation and human approval happen in the editor; this tool cannot approve or apply a plan.')]
class DraftQuestRepairPlanTool extends VirtigiaTool
{
    protected string $name = 'draft_quest_repair_plan';

    public function __construct(private readonly McpWorldService $worlds, private readonly RepairWorkflow $workflow) {}

    public function handle(Request $request): ResponseFactory
    {
        $data = $request->validate(['world' => ['nullable', 'string'], 'issue_id' => ['required_without:plan_id', 'integer', 'min:1'], 'plan_id' => ['nullable', 'integer', 'min:1'], 'expected_revision' => ['required_with:plan_id', 'integer', 'min:1'], 'groups' => ['required_with:plan_id', 'array', 'min:1', 'max:20']]);
        $world = $this->worlds->use($data['world'] ?? null);
        try {
            if (isset($data['plan_id'])) {
                $plan = QuestRepairPlan::query()->where('world', $world)->findOrFail($data['plan_id']);
                $plan = $this->workflow->revise($request->user(), $plan, $data['expected_revision'], $data['groups']);
            } else {
                $plan = $this->workflow->create($request->user(), $world, $data['issue_id'], $data['groups'] ?? null);
            }

            return Response::structured(['ok' => true, 'requires_simulation_and_human_approval' => true, 'plan' => $plan->toArray()]);
        } catch (ValidationException $e) {
            return Response::structured(['ok' => false, 'errors' => $e->errors()]);
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'world' => $schema->string()->description('World slug. Defaults to retro.'),
            'issue_id' => $schema->integer()->min(1)->description('Required when creating. Read get_quest_safety_report first.'),
            'plan_id' => $schema->integer()->min(1)->description('Existing editable plan to revise.'),
            'expected_revision' => $schema->integer()->min(1)->description('Required on revision; read get_quest_repair_plan first.'),
            'groups' => $schema->array()->items($schema->object([
                'id' => $schema->string()->required(), 'title' => $schema->string()->required(), 'rationale' => $schema->string()->required(),
                'risks' => $schema->array()->items($schema->string())->required(),
                'depends_on' => $schema->array()->items($schema->string())->required(),
                'exclusive_with' => $schema->array()->items($schema->string())->required(),
                'manual_instructions' => $schema->array()->items($schema->string())->required(),
                'expected_effect' => $schema->string()->required(),
                'operations' => $schema->array()->items($schema->object(['type' => $schema->string()->enum(['patch_dialog'])->required(), 'dialog_id' => $schema->integer()->required(), 'data' => $schema->object(['nodes' => $schema->array()->items($schema->object()), 'edges' => $schema->array()->items($schema->object())])->required()]))->required(),
            ]))->description('Optional on create: omit for built-in suggestions; required when revising.'),
        ];
    }
}
