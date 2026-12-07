<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RemoteItemBindingMigrationTest extends TestCase
{
    private string $originalDefaultConnection;

    private string $databasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalDefaultConnection = config('database.default');
        $this->databasePath = database_path('testing-remote-item-binding.sqlite');

        File::delete($this->databasePath);
        File::put($this->databasePath, '');

        config()->set('database.connections.remote_item_binding', [
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        config()->set('database.default', 'remote_item_binding');
        DB::purge('remote_item_binding');

        Schema::create('base_items', function (Blueprint $table): void {
            $table->id();
            $table->json('attributes')->nullable();
        });
    }

    protected function tearDown(): void
    {
        config()->set('database.default', $this->originalDefaultConnection);
        DB::purge('remote_item_binding');
        File::delete($this->databasePath);

        parent::tearDown();
    }

    public function test_it_writes_binding_from_legacy_flags(): void
    {
        DB::table('base_items')->insert([
            ['id' => 1, 'attributes' => json_encode(['isBoundToOwner' => true, 'description' => 'Żółw'], JSON_UNESCAPED_UNICODE)],
            ['id' => 2, 'attributes' => json_encode(['isPermanentlyBounded' => true, 'isBindsAfterEquip' => true])],
            ['id' => 3, 'attributes' => json_encode(['isBindsAfterEquip' => true])],
            ['id' => 4, 'attributes' => json_encode(['needLevel' => 10])],
            ['id' => 5, 'attributes' => null],
            ['id' => 6, 'attributes' => json_encode(['isBoundToOwner' => false])],
        ]);

        $migration = require database_path('migrations/remote/2026_12_07_200000_add_binding_attribute_to_base_items.php');
        $migration->up();
        $migration->up();

        $this->assertSame(['description' => 'Żółw', 'binding' => 'BOUND'], $this->attributes(1));
        $this->assertSame(['binding' => 'PERMANENTLY_BOUND'], $this->attributes(2));
        $this->assertSame(['binding' => 'BINDS_ON_EQUIP'], $this->attributes(3));
        $this->assertSame(['needLevel' => 10], $this->attributes(4));
        $this->assertNull(DB::table('base_items')->where('id', 5)->value('attributes'));
        $this->assertNull(DB::table('base_items')->where('id', 6)->value('attributes'));
    }

    public function test_phase_two_removes_legacy_binding_flags_and_rewrites_legendary_bonus(): void
    {
        DB::table('base_items')->insert([
            ['id' => 1, 'attributes' => json_encode(['binding' => 'BOUND', 'isBoundToOwner' => true, 'description' => 'Żółw'], JSON_UNESCAPED_UNICODE)],
            ['id' => 2, 'attributes' => json_encode(['isPermanentlyBounded' => true, 'isBindsAfterEquip' => true])],
            ['id' => 3, 'attributes' => json_encode(['isBoundToOwner' => false])],
            ['id' => 4, 'attributes' => json_encode(['legendaryBon' => ['pushBack', '8'], 'needLevel' => 10])],
            ['id' => 5, 'attributes' => json_encode(['legendaryBon' => ['glareChanceAfterGetHit', 5]])],
            ['id' => 6, 'attributes' => json_encode(['legendaryBonuses' => [['type' => 'pushBack', 'value' => 8]], 'needLevel' => 10])],
            ['id' => 7, 'attributes' => json_encode(['isBindPermanentlyAfterBuy' => true, 'needLevel' => 1])],
            ['id' => 8, 'attributes' => null],
        ]);

        $migration = require database_path('migrations/remote/2026_12_07_210000_finish_item_attributes_phase_two_on_base_items.php');
        $migration->up();
        $migration->up();

        $this->assertSame(['description' => 'Żółw', 'binding' => 'BOUND'], $this->attributes(1));
        $this->assertSame(['binding' => 'PERMANENTLY_BOUND'], $this->attributes(2));
        $this->assertNull(DB::table('base_items')->where('id', 3)->value('attributes'));
        $this->assertSame(['legendaryBonuses' => [['type' => 'pushBack', 'value' => 8]], 'needLevel' => 10], $this->attributes(4));
        $this->assertNull(DB::table('base_items')->where('id', 5)->value('attributes'), 'unknown legendary bonus types are dropped');
        $this->assertSame(['legendaryBonuses' => [['type' => 'pushBack', 'value' => 8]], 'needLevel' => 10], $this->attributes(6));
        $this->assertSame(['needLevel' => 1], $this->attributes(7));
        $this->assertNull(DB::table('base_items')->where('id', 8)->value('attributes'));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function attributes(int $id): ?array
    {
        return json_decode((string) DB::table('base_items')->where('id', $id)->value('attributes'), true);
    }
}
