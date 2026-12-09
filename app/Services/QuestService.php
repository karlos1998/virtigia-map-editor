<?php

namespace App\Services;

use App\Http\Resources\QuestListResource;
use App\Models\Quest;
use Karlos3098\LaravelPrimevueTableService\Services\BaseService;
use Karlos3098\LaravelPrimevueTableService\Services\Columns\TableDropdownColumn;
use Karlos3098\LaravelPrimevueTableService\Services\Columns\TableDropdownOptions\TableDropdownOption;
use Karlos3098\LaravelPrimevueTableService\Services\TableService;

final class QuestService extends BaseService
{
    public function __construct(
        private readonly Quest $questModel,
    ) {}

    public function findAll()
    {
        return $this->fetchData(
            QuestListResource::class,
            $this->questModel,
            new TableService(
                columns: [
                    'integrity' => new TableDropdownColumn(placeholder: 'Analiza wymian', options: [
                        new TableDropdownOption('Z ostrzeżeniami', fn ($query) => app(DialogIntegrityService::class)->filter($query, true, 'issues')),
                        new TableDropdownOption('Nieprzeanalizowane', fn ($query) => app(DialogIntegrityService::class)->filter($query, true, 'pending')),
                        new TableDropdownOption('Analiza niepełna', fn ($query) => app(DialogIntegrityService::class)->filter($query, true, 'incomplete')),
                    ]),
                    'is_daily' => new TableDropdownColumn(
                        placeholder: 'Dzienny',
                        options: [
                            new TableDropdownOption('Tak', fn ($query) => $query->whereHas('steps', fn ($q) => $q->where('auto_advance_next_day', true))),
                            new TableDropdownOption('Nie', fn ($query) => $query->whereDoesntHave('steps', fn ($q) => $q->where('auto_advance_next_day', true))),
                        ]
                    ),
                ],
                globalFilterColumns: ['name']
            ),
        );
    }

    /** @param list<int> $seasonalEventIds */
    public function syncSeasonalEvents(Quest $quest, array $seasonalEventIds): void
    {
        $quest->seasonalEvents()->sync($seasonalEventIds);
    }
}
