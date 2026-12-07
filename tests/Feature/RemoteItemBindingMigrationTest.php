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

        $this->assertSame(['description' => 'Żółw', 'binding' => 'BOUND', 'isBoundToOwner' => true], $this->attributes(1));
        $this->assertSame(['binding' => 'PERMANENTLY_BOUND', 'isPermanentlyBounded' => true], $this->attributes(2));
        $this->assertSame(['binding' => 'BINDS_ON_EQUIP', 'isBindsAfterEquip' => true], $this->attributes(3));
        $this->assertSame(['needLevel' => 10], $this->attributes(4));
        $this->assertNull(DB::table('base_items')->where('id', 5)->value('attributes'));
        $this->assertSame(['isBoundToOwner' => false], $this->attributes(6));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function attributes(int $id): ?array
    {
        return json_decode((string) DB::table('base_items')->where('id', $id)->value('attributes'), true);
    }
}
