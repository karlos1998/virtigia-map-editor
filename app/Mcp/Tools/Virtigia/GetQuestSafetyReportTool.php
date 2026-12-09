<?php

namespace App\Mcp\Tools\Virtigia;

#[\Laravel\Mcp\Server\Attributes\Description('Read stored quest safety findings, freshness, counterexample traces, spatial diagnostics, assumptions and administrator triage. Read-only: missing or incomplete audit never means a quest is safe. Select exactly one quest_id or dialog_id.')]
#[\Laravel\Mcp\Server\Tools\Annotations\IsReadOnly]
class GetQuestSafetyReportTool extends VirtigiaTool
{
    protected string $name = 'get_quest_safety_report';

    public function __construct(private readonly \App\Services\Mcp\McpWorldService $worlds, private readonly \App\Services\QuestSafety\QuestSafetyService $safety) {}

    public function handle(\Laravel\Mcp\Request $request): \Laravel\Mcp\ResponseFactory
    {
        $data = $request->validate(['world' => ['nullable', 'string'], 'quest_id' => ['required_without:dialog_id', 'prohibits:dialog_id', 'integer', 'min:1'], 'dialog_id' => ['required_without:quest_id', 'prohibits:quest_id', 'integer', 'min:1']]);
        $world = $this->worlds->use($data['world'] ?? null);
        $result = $this->safety->inspect((new \App\Models\Quest)->getConnection(), $data['quest_id'] ?? null, $data['dialog_id'] ?? null, $world);

        return \Laravel\Mcp\Response::structured(['world' => $world, ...$result]);
    }

    public function schema(\Illuminate\Contracts\JsonSchema\JsonSchema $schema): array
    {
        return ['world' => $schema->string()->description('World slug. Defaults to retro.'), 'quest_id' => $schema->integer()->min(1)->description('Exactly one quest_id or dialog_id is required.'), 'dialog_id' => $schema->integer()->min(1)->description('Exactly one quest_id or dialog_id is required.')];
    }
}
