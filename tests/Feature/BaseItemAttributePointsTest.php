<?php

namespace Tests\Feature;

use App\Models\BaseItem;
use App\Models\DynamicModel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BaseItemAttributePointsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DynamicModel::setGlobalConnection(config('database.default'));
        Schema::create('base_items', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->json('attributes')->nullable();
            $table->json('attribute_points')->nullable();
            $table->json('manual_attribute_points')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        DynamicModel::clearGlobalConnection();

        parent::tearDown();
    }

    public function test_empty_point_arrays_are_stored_as_objects_when_creating_items(): void
    {
        $item = BaseItem::query()->create([
            'name' => 'List do Aberyta',
            'attribute_points' => [],
            'manual_attribute_points' => [],
        ]);

        $this->assertEmptyPointObjects($item->fresh());
    }

    public function test_clearing_existing_points_stores_empty_objects(): void
    {
        $item = BaseItem::query()->create([
            'name' => 'Przedmiot testowy',
            'attribute_points' => ['strength' => 3],
            'manual_attribute_points' => ['counter' => 5],
        ]);

        $item->update(['attribute_points' => [], 'manual_attribute_points' => []]);

        $this->assertEmptyPointObjects($item->fresh());
    }

    public function test_saving_and_cloning_legacy_items_normalizes_empty_arrays(): void
    {
        $item = BaseItem::query()->create(['name' => 'Stary przedmiot']);
        BaseItem::query()->whereKey($item->id)->update([
            'attribute_points' => ' [ ] ',
            'manual_attribute_points' => '[]',
        ]);
        $item->refresh();

        $clone = $item->replicate();
        $clone->save();
        $this->assertEmptyPointObjects($clone->fresh());

        $item->update(['name' => 'Zmieniony przedmiot']);
        $this->assertTrue($item->wasChanged('attribute_points'));
        $this->assertTrue($item->wasChanged('manual_attribute_points'));
        $this->assertEmptyPointObjects($item->fresh());

        $item->refresh();
        $item->update(['name' => 'Ponownie zmieniony przedmiot']);
        $this->assertFalse($item->wasChanged('attribute_points'));
        $this->assertFalse($item->wasChanged('manual_attribute_points'));
    }

    #[DataProvider('validPointAllocations')]
    public function test_saving_preserves_valid_point_allocations(?array $points, ?array $manualPoints): void
    {
        $item = BaseItem::query()->create([
            'name' => 'Przedmiot testowy',
            'attribute_points' => $points === [] ? (object) [] : $points,
            'manual_attribute_points' => $manualPoints === [] ? (object) [] : $manualPoints,
        ]);

        $item->refresh();
        $item->update(['name' => 'Zmieniony przedmiot']);
        $item->refresh();

        foreach (['attribute_points' => $points, 'manual_attribute_points' => $manualPoints] as $field => $expected) {
            $this->assertSame($expected, $item->getAttribute($field));
            if ($expected === null) {
                $this->assertNull($item->getRawOriginal($field));
            } else {
                $this->assertIsObject(json_decode($item->getRawOriginal($field), flags: JSON_THROW_ON_ERROR));
                $this->assertSame($expected, json_decode($item->getRawOriginal($field), true, flags: JSON_THROW_ON_ERROR));
            }
        }
    }

    public static function validPointAllocations(): array
    {
        return [
            'null' => [null, null],
            'empty object' => [[], []],
            'populated object including zero' => [['armor' => 5, 'strength' => 0], ['counter' => 3, 'pierce' => 0]],
        ];
    }

    private function assertEmptyPointObjects(BaseItem $item): void
    {
        foreach (['attribute_points', 'manual_attribute_points'] as $field) {
            $this->assertSame('{}', $item->getRawOriginal($field));
            $this->assertSame([], $item->getAttribute($field));
        }
    }
}
