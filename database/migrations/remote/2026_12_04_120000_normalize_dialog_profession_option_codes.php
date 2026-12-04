<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const LEGACY_NAMES = [
        'wojownik' => 'w',
        'paladyn' => 'p',
        'mag' => 'm',
        'tancerz ostrzy' => 'b',
        'tropiciel' => 't',
        'łowca' => 'h',
        'lowca' => 'h',
    ];

    public function up(): void
    {
        $connection = DB::connection($this->getConnection());

        $connection->transaction(function () use ($connection): void {
            $connection->table('dialog_nodes')->where('type', 'profession')
                ->chunkById(100, function (Collection $nodes) use ($connection): void {
                    $options = $connection->table('dialog_node_options')
                        ->whereIn('node_id', $nodes->pluck('id'))
                        ->orderBy('id')
                        ->get(['id', 'node_id', 'label'])
                        ->groupBy('node_id');

                    foreach ($options as $nodeId => $nodeOptions) {
                        $seen = [];
                        foreach ($nodeOptions as $option) {
                            $code = $this->professionCode($option->label);
                            if ($code === null) {
                                throw new RuntimeException("Węzeł profesji #{$nodeId}, opcja #{$option->id}: nierozpoznana etykieta.");
                            }
                            if (isset($seen[$code])) {
                                throw new RuntimeException("Węzeł profesji #{$nodeId}: opcje #{$seen[$code]} i #{$option->id} mają ten sam kod {$code}.");
                            }
                            $seen[$code] = $option->id;

                            if ($option->label !== $code) {
                                $connection->table('dialog_node_options')->where('id', $option->id)->update(['label' => $code]);
                            }
                        }
                    }
                }, 'id');
        });
    }

    private function professionCode(?string $label): ?string
    {
        $label = mb_strtolower(trim($label ?? ''));
        if (preg_match('/\A([wpmbth])(?:\s*-\s*\S.*)?\z/u', $label, $matches) === 1) {
            return $matches[1];
        }

        return self::LEGACY_NAMES[$label] ?? null;
    }

    /** The previous engine also accepts bare codes. The original display labels cannot be reconstructed. */
    public function down(): void {}
};
