# Schemat commitów AI

`draft_change_set` przyjmuje uporządkowaną tablicę `operations`. Operacje tworzące obiekty muszą wystąpić przed operacjami, które odwołują się do ich tymczasowych kluczy.

## Quest

```json
{
  "type": "create_quest",
  "key": "roan_missing_package",
  "data": {
    "name": "Zaginiona przesyłka Roana",
    "steps": [
      {"key": "ask_roan", "name": "Porozmawiaj z Roanem", "description": "Dowiedz się, co zaginęło."},
      {
        "key": "hunt_rabbits",
        "name": "Upoluj króliki",
        "description": "Zdobądź pięć porcji mięsa.",
        "auto_progress": {
          "type": "mobs",
          "mobs": [
            {"type": "base_npc", "base_npc_id": 321, "quantity": 5}
          ]
        }
      },
      {"key": "return_roan", "name": "Wróć do Roana", "description": "Przekaż Roanowi mięso."}
    ]
  }
}
```

`description` jest wyłącznie tekstem dla gracza. Zabijanie mobów, upływ czasu i przejście następnego dnia muszą być zapisane w rzeczywistych polach progresu. Pełny schemat i reguły weryfikacji opisuje [quest-progress.md](quest-progress.md).

## Edycja mechaniki istniejącego questa

Najpierw wywołaj `get_quest`, aby pobrać prawdziwe `quest_id` i `step_id`. `patch_quest` zmienia tylko wymienione pola. Ustawienie `auto_progress` na `null` usuwa poprzedni automatyczny warunek.

```json
{
  "type": "patch_quest",
  "quest_id": 139,
  "data": {
    "steps": [
      {
        "step_id": 9001,
        "auto_progress": {
          "type": "mobs",
          "mobs": [
            {"type": "base_npc", "base_npc_id": 1189, "quantity": 10},
            {"type": "base_npc", "base_npc_id": 1190, "quantity": 1}
          ]
        }
      }
    ]
  }
}
```

Po zastosowaniu commita ponownie wywołaj `get_quest` i porównaj wszystkie ID, ilości oraz kolejność kroków.

W dialogach odwołuj się do utworzonych rekordów przez `@quest:roan_missing_package` oraz `@step:roan_missing_package:ask_roan`.

BaseItem utworzony w tym samym commicie można wskazać w `addItems` lub regułach `items` przez `@item:<key>`. Odebranie wymaganych itemów realizuje `items` z `consume: true`. Szczegóły i zasady grafiki opisuje [base-items.md](base-items.md).

## Dialog

Przed pracą z dialogiem przeczytaj [dialog-mechanics.md](dialog-mechanics.md) i wywołaj `get_dialog_capabilities`.

```json
{
  "type": "create_dialog",
  "key": "roan_package_dialog",
  "data": {
    "name": "Roan — zaginiona przesyłka",
    "nodes": [
      {
        "key": "start",
        "type": "start",
        "position": {"x": 0, "y": 0},
        "options": []
      },
      {
        "key": "question",
        "type": "special",
        "position": {"x": 250, "y": 0},
        "content": "Ej, wędrowcze. Moja przesyłka gdzieś przepadła.",
        "options": [
          {
            "key": "accept",
            "label": "Pomogę jej poszukać.",
            "additional_actions": {
              "setQuestStep": {"value": "@step:roan_missing_package:ask_roan"}
            }
          },
          {"key": "decline", "label": "Nie mam teraz czasu."}
        ]
      },
      {
        "key": "accepted",
        "type": "special",
        "position": {"x": 500, "y": 0},
        "content": "Wiedziałem, że można na ciebie liczyć.",
        "options": [{"key": "bye", "label": "Rozejrzę się."}]
      }
    ],
    "edges": [
      {"source_node_key": "start", "target_node_key": "question"},
      {"source_node_key": "question", "source_option_key": "accept", "target_node_key": "accepted"}
    ]
  }
}
```

Opcja bez krawędzi zamyka rozmowę. `additional_action` służy wyłącznie pojedynczym akcjom enum, np. `HEAL`; akcje questa zapisuj w `additional_actions`.

`replace_dialog` ma ten sam `data`, ale zamiast `key` wymaga `dialog_id`. Zastępuje cały graf dialogu i powinien być używany tylko wtedy, gdy użytkownik wyraźnie chce przebudować całość.

## Edycja istniejącego dialogu

Najpierw wywołaj `get_dialog_graph`, aby pobrać stabilne identyfikatory. Następnie użyj `patch_dialog`. Pola pominięte w patchu nie są zmieniane, więc istniejące sklepy, hotele i pozostałe gałęzie zostają zachowane. Po zastosowaniu commita serwer automatycznie rozkłada wszystkie węzły bez nakładania.

```json
{
  "type": "patch_dialog",
  "dialog_id": 123,
  "data": {
    "nodes": [
      {
        "id": 450,
        "options": [
          {
            "key": "ask_for_meat",
            "label": "Masz dla mnie jakieś zajęcie?",
            "rules": {"level": {"value": 10}}
          }
        ]
      },
      {
        "key": "meat_quest_offer",
        "type": "special",
        "content": "Przynieś mi pięć kawałków króliczego mięsa.",
        "options": [
          {"key": "accept", "label": "Zrobi się."},
          {"key": "decline", "label": "Może innym razem."}
        ]
      }
    ],
    "edges": [
      {
        "source_node_id": 450,
        "source_option_key": "ask_for_meat",
        "target_node_key": "meat_quest_offer"
      }
    ]
  }
}
```

Istniejące węzły, opcje i połączenia wskazuj przez `id`; nowe przez lokalny `key`. Nowe połączenia mogą używać `source_node_id`/`target_node_id` albo `source_node_key`/`target_node_key`. Dla nowej opcji w istniejącym węźle podaj `source_node_id` i jej `source_option_key`.

`options[].rules` kontroluje dostępność odpowiedzi. `edges[].rules` kontroluje wybór konkretnej gałęzi. To niezależne mechanizmy. Fokus kamery, minigry, teleporty, losowania, profesje, liczniki, eventy, formatowanie tekstu i wszystkie akcje są opisane w [dialog-mechanics.md](dialog-mechanics.md).

Usuwanie jest jawne przez `delete_node_ids`, `delete_option_ids` i `delete_edge_ids`. Aktualizacja istniejącego połączenia odbywa się przez wpis w `edges` zawierający jego `id`. Jeśli dialog jest współdzielony, zmiana dotyczy wszystkich korzystających z niego NPC — jest to zachowanie zamierzone.

## Przypisanie dialogu

```json
{
  "type": "assign_dialog_to_npc",
  "npc_id": 8,
  "dialog_key": "roan_package_dialog"
}
```

Można podać istniejące `dialog_id` zamiast `dialog_key`.

## Kopiowanie pakietu map między światami

W `draft_change_set` podaj świat docelowy jako `world` i umieść poniższą operację samodzielnie w `operations`.

```json
{
  "type": "copy_map_bundle",
  "data": {
    "source_world": "classic",
    "map_ids": [829, 830, 831, 832, 841, 983],
    "map_links": [{"source_id": 574, "target_id": 574}]
  }
}
```

Identyfikatory nowych map pozostają takie jak w źródle i muszą być wolne w świecie docelowym. Kopia obejmuje grafiki, kolizje, ustawienia map, BaseNPC, rozmieszczenie NPC i przejścia wewnętrzne. Każde istniejące zewnętrzne połączenie wymaga jawnego wpisu w `map_links`. Serwer odczytuje osobno oba kierunki i zachowuje ich pola. Nadmiarowe końcowe `00` po pełnej siatce kolizji zostaje usunięte z kopii.

Jeśli NPC ma przypisany dialog lub przejście wymaga przedmiotu, użyj odpowiednio `dialog_links` albo `item_links` z parami `source_id` i `target_id`. Te pola wskazują istniejące rekordy docelowe. Powiązania hotelowe wymagają osobnego przygotowania. Loot, ataki specjalne, gatunki, tagi i inne zależności świata nie są kopiowane. Sprawdź listę przejść, pozycje NPC i ostrzeżenia w zwalidowanym szkicu, a po zatwierdzeniu zweryfikuj dane w świecie docelowym.

## Nowa mapa i kolizje

Pełne zasady grafiki, kolejności bitów i wzór indeksu są w [map-authoring.md](map-authoring.md).

```json
{
  "type": "create_map",
  "key": "rabbit_meadow",
  "data": {
    "name": "Królicza polana",
    "image_data_uri": "data:image/png;base64,...",
    "blocked_tiles": [
      {"x": 0, "y": 0},
      {"x": 1, "y": 0}
    ]
  }
}
```

Zamiast `blocked_tiles` można podać pełny `collision`. Bez obu pól serwer tworzy string samych zer.

Zmiana istniejącej albo utworzonej wcześniej mapy:

```json
{
  "type": "update_map_collisions",
  "map_id": 12,
  "data": {
    "mode": "block",
    "tiles": [{"x": 7, "y": 4}]
  }
}
```

`mode` to `block`, `unblock` albo `replace`. Dla `replace` przekaż `collision`; dla pozostałych trybów przekaż `tiles`. Zamiast `map_id` można użyć `map_key` utworzonego wcześniej w tym samym commicie.

## Nowy BaseNPC i rozmieszczenie NPC

Zasady grafiki, animacji, `type`, kierunku i offsetów są w [base-npcs.md](base-npcs.md).

```json
{
  "type": "create_base_npc",
  "key": "meadow_guard",
  "data": {
    "name": "Strażnik polany",
    "image_data_uri": "data:image/gif;base64,...",
    "level": 20,
    "rank": "NORMAL",
    "category": "NPC",
    "profession": "w",
    "type": 0,
    "facing": 0,
    "draw_offset_x": 0,
    "draw_offset_y": 0
  }
}
```

Następnie można go wystawić na istniejącej albo nowej mapie:

```json
{
  "type": "place_npc",
  "base_npc_key": "meadow_guard",
  "enabled": true,
  "dialog_key": "roan_package_dialog",
  "locations": [
    {"map_key": "rabbit_meadow", "x": 21, "y": 38}
  ]
}
```

`place_npc` tworzy instancję NPC. Można użyć istniejących `base_npc_id`/`map_id` albo lokalnych `base_npc_key`/`map_key` utworzonych wcześniej w tym samym commicie.

## BaseItem

Nowy item od zera:

```json
{
  "type": "create_base_item",
  "key": "roan_token",
  "data": {
    "name": "Żeton Roana",
    "category": "quests",
    "rarity": "common",
    "price": 0,
    "currency": "unset",
    "attributes": {"description": "Dowód wykonania zadania."},
    "image_data_uri": "data:image/png;base64,..."
  }
}
```

Klon z celowymi zmianami:

```json
{
  "type": "clone_base_item",
  "key": "improved_sword",
  "source_base_item_id": 123,
  "data": {
    "name": "Wzmocniony miecz",
    "rarity": "heroic",
    "attributes_patch": {"physicalDamage": [120, 150]},
    "remove_attributes": ["oldBonus"]
  }
}
```

Edycja istniejącego itemu ma `type: update_base_item`, `item_id` i ten sam kształt `data`. `attributes_patch` zachowuje wszystkie niewymienione klucze; `attributes` zastępuje całość.

## Sklep i loot BaseNPC

```json
{
  "type": "attach_item_to_shop",
  "item_key": "improved_sword",
  "shop_id": 44,
  "position": 17
}
```

Pozycja musi być wolna i mieścić się w `0–79`. Można zamiast niej podać zgodne `row` (`0–9`) i `column` (`0–7`). Zawsze wcześniej wywołaj `get_shop_inventory`.

```json
{
  "type": "attach_item_to_base_npc_loot",
  "item_key": "improved_sword",
  "base_npc_id": 934
}
```

Istniejący item wskazuje się przez `item_id`, a utworzony wcześniej w tym commicie przez `item_key`. BaseNPC wskazuje się przez istniejące `base_npc_id` albo `base_npc_key` utworzone wcześniej w tym commicie.

## Przejścia między mapami

Przed przygotowaniem operacji przeczytaj [map-transitions.md](map-transitions.md) i wywołaj `inspect_map_transitions` dla obu map. Jeden rekord oznacza tylko jeden kierunek.

```json
{
  "type": "create_map_transition",
  "data": {
    "source_map_id": 1,
    "source_x": 47,
    "source_y": 18,
    "destination_map_id": 22,
    "destination_x": 0,
    "destination_y": 18,
    "min_level": 20,
    "max_level": 80,
    "required_base_item_id": 25543
  }
}
```

Dla przejścia dwukierunkowego dodaj drugą operację `create_map_transition` z odwróconymi mapami i współrzędnymi. Każdy kierunek ma własne ograniczenia.

Edycja istniejącego rekordu zmienia wyłącznie wymienione pola:

```json
{
  "type": "update_map_transition",
  "transition_id": 912,
  "data": {
    "destination_x": 1,
    "destination_y": 18,
    "min_level": null,
    "required_base_item_id": null
  }
}
```

Nowy item utworzony wcześniej w tym samym commicie można wskazać przez `required_base_item_key`. Nie podawaj go jednocześnie z `required_base_item_id`.

```json
{
  "type": "delete_map_transition",
  "transition_id": 912
}
```

Usunięcie dotyczy tylko wskazanego kierunku i jest odrzucane, jeśli przejście należy do pokoju hotelowego.
