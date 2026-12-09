<?php

namespace App\Services\QuestSafety;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RepairPlanner
{
    public function suggest(WorldSnapshot $world, array $issue): array
    {
        $automatic = $this->atomicExchange($world, $issue);
        if ($automatic !== null) {
            return [$automatic];
        }
        $code = $issue['code'] ?? 'unknown';
        $instructions = match (true) {
            str_contains($code, 'death'),str_contains($code, 'battle_loss'),str_contains($code, 'exit') => [
                'Ustal w śladzie, który NPC/przedmiot zapewniał pierwsze wejście i co zostało przy nim zużyte.',
                'Dodaj powrót tylko dla etapu po opłaceniu wejścia. Jeżeli etap nie rozróżnia wpuszczonych graczy, najpierw potrzebny jest osobny etap lub licznik — nie dodawaj darmowego wejścia wszystkim.',
                'Zachowaj pierwotną opłatę, sprawdź miejsce lądowania i ponowną rozmowę po odrodzeniu oraz po wyjściu zwojem.',
            ],
            str_contains($code, 'loot'),str_contains($code, 'item_loss') => [
                'Wskaż dokładny przedmiot ze śladu i wszystkie dostępne źródła jego ponownego zdobycia.',
                'Przygotuj ponowne wydanie lub walkę wyłącznie na właściwym etapie i przy braku przedmiotu. Zachowaj nagrodę po zwycięstwie; nie przyznawaj jej przed walką.',
                'Sprawdź możliwość wielokrotnego pobrania/sprzedaży nagrody, przydział w grupie i pełną torbę. Nierozstrzygnięte mechaniki wymagają ręcznej oceny.',
            ],
            str_contains($code, 'npc_unreachable'),str_contains($code, 'teleport_landing') => [
                'Sprawdź mapę, wskazane kolizje, blokujących NPC oraz wszystkie znane wejścia.',
                'Wybierz prawidłowe pole dojścia lub lądowania. Nie usuwaj kolizji ani strażnika bez oceny ich roli fabularnej.',
                'Przygotuj osobny szkic mapy/przejścia i ponów audyt po jego sprawdzeniu. Symulacja tego planu obsługuje obecnie patche dialogów.',
            ],
            default => [
                'Przejrzyj scenariusz, warunki i stan gracza przed oraz po zdarzeniu.',
                'Przygotuj precyzyjny patch zachowujący istniejące dialogi, nagrody i warunki innych questów.',
                'Sprawdź wszystkie zmienione gałęzie i powiązane questy; brak danych nie jest potwierdzeniem naprawy.',
            ],
        };

        return [['id' => 'diagnosis', 'title' => 'Opracuj poprawkę na podstawie scenariusza', 'rationale' => 'Brak wystarczających danych do jednoznacznego, automatycznego patcha. Plan nie zmienia treści gry przez zgadywanie.', 'risks' => ['Wymaga przygotowania konkretnych operacji przez autora lub AI przez MCP.'], 'depends_on' => [], 'exclusive_with' => [], 'operations' => [], 'manual_instructions' => $instructions, 'expected_effect' => 'Przywrócenie drogi kontynuacji bez darmowych nagród i obejścia pierwszego wejścia.']];
    }

    /** Moving consumption is one indivisible group, not two independently approvable edits. */
    private function atomicExchange(WorldSnapshot $world, array $issue): ?array
    {
        if (! in_array($issue['code'] ?? null, ['unrecoverable_interruption', \App\Enums\DialogIntegrityIssueCode::UncheckpointedConsumption->value], true)) {
            return null;
        }
        $middle = $world->data['nodes'][$issue['before']['node'] ?? 0] ?? null;
        if ($middle === null || $middle['type'] !== 'special' || $middle['additional_actions'] !== [] || count($middle['options']) !== 1) {
            return null;
        }
        $final = $middle['options'][0];
        if (($final['additional_action'] ?? null) !== null || $final['additional_actions'] !== []) {
            return null;
        }
        $out = $world->edgesByOption[$final['id']] ?? [];
        if (count($out) !== 1 || $out[0]['rules'] !== []) {
            return null;
        }
        $reward = $world->data['nodes'][$out[0]['target_node_id']] ?? [];
        if (($reward['type'] ?? null) !== 'special' || (! isset($reward['additional_actions']['setQuestStep']) && ! isset($reward['additional_actions']['addItems']))) {
            return null;
        }
        $incoming = null;
        foreach ($issue['trace'] ?? [] as $entry) {
            if (($entry['type'] ?? null) === 'edge' && ($entry['target_node_id'] ?? null) === $middle['id']) {
                $incoming = $entry['id'];
            }
        }
        $edge = null;
        foreach ($world->data['edges'] as $candidate) {
            if ($candidate['id'] === $incoming) {
                $edge = $candidate;
                break;
            }
        }
        if ($edge === null || $edge['source_option_id'] === null) {
            return null;
        }
        $source = $world->options[$edge['source_option_id']] ?? null;
        if ($source === null || $source['additional_actions'] !== [] || ($source['additional_action'] ?? null) !== null) {
            return null;
        }
        $candidates = [];
        foreach (['option' => $source['rules'], 'edge' => $edge['rules']] as $where => $rules) {
            foreach ($rules as $kind => $rule) {
                if ($rule['consume'] ?? false) {
                    if ($kind !== 'items') {
                        return null;
                    }$candidates[] = ['where' => $where, 'rules' => $rules, 'rule' => $rule];
                }
            }
        }
        if (count($candidates) !== 1) {
            return null;
        }
        $payment = $candidates[0];
        $oldRule = $payment['rule'];
        $late = $final['rules'];
        $lateItems = $late['items'] ?? ['value' => [], 'value2' => [], 'consume' => true];
        if (isset($late['items']) && ! ($lateItems['consume'] ?? false)) {
            return null;
        }
        if (array_intersect((array) $lateItems['value'], (array) $oldRule['value']) !== []) {
            return null;
        }
        $late['items'] = ['value' => [...array_values((array) $lateItems['value']), ...array_values((array) $oldRule['value'])], 'value2' => [
            ...array_map(fn ($i) => max(1, (int) (((array) ($lateItems['value2'] ?? []))[$i] ?? 1)), array_keys(array_values((array) $lateItems['value']))),
            ...array_map(fn ($i) => max(1, (int) (((array) ($oldRule['value2'] ?? []))[$i] ?? 1)), array_keys(array_values((array) $oldRule['value']))),
        ], 'consume' => true];
        $early = $payment['rules'];
        $early['items']['consume'] = false;
        $nodes = [['id' => $middle['id'], 'options' => [['id' => $final['id'], 'rules' => $late]]]];
        $edges = [];
        if ($payment['where'] === 'edge') {
            $edges[] = ['id' => $edge['id'], 'rules' => $early];
        } else {
            $nodes[] = ['id' => $source['node_id'], 'options' => [['id' => $source['id'], 'rules' => $early]]];
        }

        return ['id' => 'atomic-exchange', 'title' => 'Pobierz komplet składników dopiero przy wydaniu nagrody', 'rationale' => 'Przerwanie rozmowy przed końcowym potwierdzeniem zachowa składniki. Pierwsza opcja nadal sprawdzi ich posiadanie, a ostatnia pobierze całość.', 'risks' => ['Zmienia moment pobrania składników. Współdzielony dialog wymaga sprawdzenia pozostałych questów.'], 'depends_on' => [], 'exclusive_with' => [],
            'operations' => [['type' => 'patch_dialog', 'dialog_id' => $middle['dialog_id'], 'data' => ['nodes' => $nodes, 'edges' => $edges]]],
            'manual_instructions' => [], 'expected_effect' => 'Usunięcie blokady po przerwaniu wymiany; obie zmiany muszą zostać zastosowane razem.'];
    }

    public function validate(array $groups): array
    {
        Validator::make(['groups' => $groups], [
            'groups' => ['required', 'array', 'min:1', 'max:20'], 'groups.*.id' => ['required', 'string', 'regex:/^[a-zA-Z0-9_-]+$/D', 'max:80', 'distinct'],
            'groups.*.title' => ['required', 'string', 'max:250'], 'groups.*.rationale' => ['required', 'string', 'max:5000'],
            'groups.*.operations' => ['present', 'array', 'max:50'], 'groups.*.depends_on' => ['present', 'array', 'max:20'], 'groups.*.depends_on.*' => ['string', 'distinct'],
            'groups.*.exclusive_with' => ['present', 'array', 'max:20'], 'groups.*.exclusive_with.*' => ['string', 'distinct'],
            'groups.*.risks' => ['present', 'array', 'max:20'], 'groups.*.risks.*' => ['string', 'max:2000'],
            'groups.*.manual_instructions' => ['present', 'array', 'max:20'], 'groups.*.manual_instructions.*' => ['string', 'max:2000'],
            'groups.*.expected_effect' => ['required', 'string', 'max:5000'],
        ])->validate();
        $byId = array_column($groups, null, 'id');
        $done = [];
        $visiting = [];
        $visit = function (string $id) use (&$visit, &$done, &$visiting, $byId): void {
            if (isset($visiting[$id])) {
                $this->fail('Plan zawiera cykl zależności.');
            }
            if (isset($done[$id])) {
                return;
            }
            if (! isset($byId[$id])) {
                $this->fail('Plan odwołuje się do nieistniejącego pakietu.');
            }
            $visiting[$id] = true;
            foreach ($byId[$id]['depends_on'] as $dependency) {
                $visit($dependency);
            }
            foreach ($byId[$id]['exclusive_with'] as $other) {
                if (! isset($byId[$other]) || $other === $id) {
                    $this->fail('Nieprawidłowe wykluczenie pakietów.');
                }
            }
            unset($visiting[$id]);
            $done[$id] = true;
        };
        foreach (array_keys($byId) as $id) {
            $visit($id);
        }

        return $groups;
    }

    public function select(array $groups, array $selected): array
    {
        $this->validate($groups);
        if ($selected === [] || count($selected) !== count(array_unique($selected))) {
            $this->fail('Wybierz niepowtarzające się pakiety zmian.');
        }
        $byId = array_column($groups, null, 'id');
        $operations = [];
        foreach ($selected as $id) {
            $group = $byId[$id] ?? null;
            if ($group === null || $group['operations'] === []) {
                $this->fail('Wybrano nieznany pakiet albo zadanie bez gotowych operacji.');
            }
            if (array_diff($group['depends_on'], $selected) !== []) {
                $this->fail('Brakuje wymaganych pakietów zależnych.');
            }
            if (array_intersect($group['exclusive_with'], $selected) !== []) {
                $this->fail('Wybrane rozwiązania wzajemnie się wykluczają.');
            }
        }
        $done = [];
        $append = function (string $id) use (&$append, &$done, &$operations, $byId): void {
            if (isset($done[$id])) {
                return;
            }
            foreach ($byId[$id]['depends_on'] as $dependency) {
                $append($dependency);
            }
            array_push($operations, ...$byId[$id]['operations']);
            $done[$id] = true;
        };
        foreach (array_keys($byId) as $id) {
            if (in_array($id, $selected, true)) {
                $append($id);
            }
        }
        if (count($operations) > 30) {
            $this->fail('Jedna akceptacja może zawierać najwyżej 30 operacji.');
        }

        return $operations;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['selected' => $message]);
    }
}
