<?php

namespace Tests\Feature;

use App\Http\Requests\LayoutDialogNodesRequest;
use App\Models\Dialog;
use App\Models\DialogEdge;
use App\Models\DynamicModel;
use App\Services\DialogReferenceService;
use App\Services\DialogService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class DialogEditorToolsTest extends TestCase
{
    private const string CONNECTION = 'dialog_editor_tools';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.connections.'.self::CONNECTION, [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge(self::CONNECTION);
        DynamicModel::setGlobalConnection(self::CONNECTION);

        $this->createTables();
        $this->createDialogs();
    }

    protected function tearDown(): void
    {
        DynamicModel::clearGlobalConnection();
        DB::purge(self::CONNECTION);

        parent::tearDown();
    }

    public function test_it_moves_a_transition_to_another_node_and_keeps_its_rules(): void
    {
        $edge = DialogEdge::query()->findOrFail(40);

        DialogEdge::withoutEvents(fn () => app(DialogService::class)->retargetEdge(Dialog::query()->findOrFail(1), $edge, 12));

        $edge->refresh();
        $this->assertSame(12, (int) $edge->target_node_id);
        $this->assertSame(30, (int) $edge->source_option_id);
        $this->assertSame(500, data_get($edge->rules, 'gold.value'));
    }

    public function test_it_does_not_move_a_transition_to_a_node_from_another_dialog(): void
    {
        $this->expectException(ModelNotFoundException::class);

        app(DialogService::class)->retargetEdge(Dialog::query()->findOrFail(1), DialogEdge::query()->findOrFail(40), 20);
    }

    public function test_it_does_not_move_a_transition_that_belongs_to_another_dialog(): void
    {
        $this->expectException(NotFoundHttpException::class);

        app(DialogService::class)->retargetEdge(Dialog::query()->findOrFail(2), DialogEdge::query()->findOrFail(40), 20);
    }

    public function test_it_names_everything_used_by_rules_and_actions(): void
    {
        $references = app(DialogReferenceService::class)->forDialog(Dialog::query()->findOrFail(1));

        $this->assertSame('Miecz', $references['items']->{7}['name']);
        $this->assertSame('Mikstura', $references['items']->{8}['name']);
        $this->assertObjectNotHasProperty('9', $references['items']);
        $this->assertSame(['name' => 'Oddaj miecz', 'quest_id' => 3], $references['steps']->{5});
        $this->assertSame('Zadanie kowala', $references['quests']->{3});
        $this->assertSame('Wizyty', $references['counters']->{4});
    }

    public function test_layout_request_keeps_measured_sizes_by_node_id(): void
    {
        $request = LayoutDialogNodesRequest::create('/', 'POST', ['sizes' => [10 => ['width' => 300, 'height' => '640']]]);
        $request->setValidator(Validator::make($request->all(), $request->rules()));

        $this->assertSame([10 => ['width' => 300, 'height' => 640]], $request->sizes());
        $this->assertTrue(Validator::make(['sizes' => [10 => ['width' => 0, 'height' => 640]]], $request->rules())->fails());
    }

    private function createDialogs(): void
    {
        $database = DB::connection(self::CONNECTION);
        $database->table('dialogs')->insert([['id' => 1, 'name' => 'Kowal'], ['id' => 2, 'name' => 'Inny']]);
        $database->table('dialog_nodes')->insert([
            ['id' => 10, 'source_dialog_id' => 1, 'type' => 'special', 'position' => '{}', 'additional_actions' => json_encode(['addItems' => ['value' => [8]]])],
            ['id' => 11, 'source_dialog_id' => 1, 'type' => 'special', 'position' => '{}', 'additional_actions' => null],
            ['id' => 12, 'source_dialog_id' => 1, 'type' => 'special', 'position' => '{}', 'additional_actions' => null],
            ['id' => 20, 'source_dialog_id' => 2, 'type' => 'special', 'position' => '{}', 'additional_actions' => null],
        ]);
        $database->table('dialog_node_options')->insert([
            'id' => 30, 'node_id' => 10, 'label' => 'Kupuję',
            'rules' => json_encode(['items' => ['value' => [7]], 'questStep' => ['value' => 's-5'], 'dialogCounter' => ['value' => 4]]),
        ]);
        $database->table('dialog_edges')->insert([
            'id' => 40, 'source_dialog_id' => 1, 'source_node_id' => 10, 'source_option_id' => 30, 'target_node_id' => 11,
            'rules' => json_encode(['gold' => ['value' => 500, 'consume' => true]]),
        ]);
        $database->table('base_items')->insert([
            ['id' => 7, 'name' => 'Miecz', 'src' => 'miecz.gif'], ['id' => 8, 'name' => 'Mikstura', 'src' => 'mikstura.gif'], ['id' => 9, 'name' => 'Nieużywany', 'src' => 'x.gif'],
        ]);
        $database->table('quests')->insert(['id' => 3, 'name' => 'Zadanie kowala']);
        $database->table('quest_steps')->insert(['id' => 5, 'name' => 'Oddaj miecz', 'quest_id' => 3]);
        $database->table('dialog_counters')->insert(['id' => 4, 'name' => 'Wizyty']);
    }

    private function createTables(): void
    {
        $schema = Schema::connection(self::CONNECTION);
        $schema->create('dialogs', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        $schema->create('dialog_nodes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('source_dialog_id')->constrained('dialogs');
            $table->string('type');
            $table->json('position');
            $table->json('additional_actions')->nullable();
            $table->timestamps();
        });
        $schema->create('dialog_node_options', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('node_id')->constrained('dialog_nodes');
            $table->string('label');
            $table->integer('order')->default(0);
            $table->json('rules')->nullable();
            $table->json('additional_actions')->nullable();
            $table->timestamps();
        });
        $schema->create('dialog_edges', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('source_dialog_id')->constrained('dialogs');
            $table->foreignId('source_node_id')->nullable()->constrained('dialog_nodes');
            $table->foreignId('source_option_id')->nullable()->constrained('dialog_node_options');
            $table->foreignId('target_node_id')->constrained('dialog_nodes');
            $table->json('rules')->nullable();
            $table->timestamps();
        });

        foreach (['base_items' => 'src', 'quests' => null, 'quest_steps' => 'quest_id', 'dialog_counters' => null, 'seasonal_events' => null] as $name => $column) {
            $schema->create($name, function (Blueprint $table) use ($column): void {
                $table->id();
                $table->string('name');
                $table->softDeletes();
                $table->timestamps();

                if ($column === 'quest_id') {
                    $table->unsignedBigInteger($column);
                } elseif ($column !== null) {
                    $table->string($column);
                }
            });
        }
    }
}
