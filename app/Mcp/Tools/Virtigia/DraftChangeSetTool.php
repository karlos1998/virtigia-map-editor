<?php

namespace App\Mcp\Tools\Virtigia;

use App\Models\User;
use App\Services\Mcp\AiChangeSetService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Validate and save a previewable Virtigia content change set. This never changes game-world data. Supports rename_base_npc with existing base_npc_id and data.name plus required data.expected_name, preserving every other field with guarded apply and revert. Supports create_npc_group with data.map_id and data.npc_ids in group-only batches after check_mob_group; every pair needs a clear collision line and an exact path of at most 8 steps. Supports create_shop with explicit pricing and temporary shop_key references for inventory/dialog nodes, copy_map_bundle for cross-world map, asset, NPC and transition copying, same-world clone_map, create_hotel with assigned room entrances, map creation, renaming, image replacement and collisions, BaseNPC creation from supplied graphics and guarded update_base_npc for guaranteed_loot (requires expected_guaranteed_loot), directed transitions, quests, dialogs, placed NPCs and guarded single-location NPC moves, BaseItems including clones with new outfit uploads, shops and loot. In profession nodes set each option label to its exact enum code (w, p, m, b, t, h), once per code.')]
class DraftChangeSetTool extends VirtigiaTool
{
    protected string $name = 'draft_change_set';

    public function __construct(
        private readonly AiChangeSetService $changeSetService,
    ) {}

    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'world' => ['nullable', 'string'],
            'title' => ['required', 'string', 'max:255'],
            'prompt' => ['nullable', 'string', 'max:10000'],
            'operations' => ['required', 'array', 'min:1', 'max:30'],
        ]);

        try {
            /** @var User $user */
            $user = $request->user();
            $changeSet = $this->changeSetService->draft(
                $user,
                $validated['world'] ?? (string) config('services.virtigia_mcp.default_world', 'retro'),
                $validated['title'],
                $validated['prompt'] ?? null,
                $validated['operations'],
            );

            return Response::structured([
                'ok' => true,
                'requires_apply' => true,
                'change_set' => $this->changeSetService->present($changeSet),
            ]);
        } catch (ValidationException $exception) {
            return Response::structured(['ok' => false, 'errors' => $exception->errors()]);
        }
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'world' => $schema->string()->description('World slug. Defaults to retro.'),
            'title' => $schema->string()->max(255)->description('Short commit-style summary.')->required(),
            'prompt' => $schema->string()->description('Original user request.'),
            'operations' => $schema->array()
                ->items($schema->object([
                    'type' => $schema->string()->enum([
                        'create_quest',
                        'patch_quest',
                        'create_dialog',
                        'replace_dialog',
                        'patch_dialog',
                        'assign_dialog_to_npc',
                        'place_npc',
                        'create_npc_group',
                        'move_npc_location',
                        'remove_npc_location',
                        'create_base_item',
                        'clone_base_item',
                        'update_base_item',
                        'create_shop',
                        'attach_item_to_shop',
                        'attach_item_to_base_npc_loot',
                        'update_base_npc_loot',
                        'create_map',
                        'copy_map_bundle',
                        'clone_map',
                        'create_hotel',
                        'replace_hotel_rooms',
                        'update_map_image',
                        'rename_map',
                        'update_map_collisions',
                        'create_base_npc',
                        'update_base_npc',
                        'rename_base_npc',
                        'create_map_transition',
                        'update_map_transition',
                        'delete_map_transition',
                    ])->required(),
                    'key' => $schema->string()->description('Temporary key for a created entity, including a hotel or directed transition.'),
                    'dialog_id' => $schema->integer()->min(1),
                    'quest_id' => $schema->integer()->min(1)->description('Existing quest ID for patch_quest.'),
                    'dialog_key' => $schema->string(),
                    'hotel_id' => $schema->integer()->min(1)->description('Existing hotel for standalone replace_hotel_rooms.'),
                    'npc_id' => $schema->integer()->min(1),
                    'base_npc_id' => $schema->integer()->min(1),
                    'base_npc_key' => $schema->string()->description('Temporary key of a BaseNPC created earlier in this change set.'),
                    'map_id' => $schema->integer()->min(1)->description('Existing map ID for rename_map, update_map_image or update_map_collisions.'),
                    'map_key' => $schema->string()->description('Temporary key of a map created earlier in this change set.'),
                    'item_id' => $schema->integer()->min(1)->description('Existing BaseItem ID.'),
                    'item_key' => $schema->string()->description('Temporary key of a BaseItem created or cloned earlier in this change set.'),
                    'source_base_item_id' => $schema->integer()->min(1)->description('Existing BaseItem to clone.'),
                    'transition_id' => $schema->integer()->min(1)->description('Existing transition ID for update_map_transition or delete_map_transition.'),
                    'shop_id' => $schema->integer()->min(1),
                    'shop_key' => $schema->string()->description('Temporary key of a shop created earlier in this change set; use instead of shop_id for attach_item_to_shop.'),
                    'position' => $schema->integer()->min(0)->max(79)->description('Shop slot. position = row × 8 + column.'),
                    'row' => $schema->integer()->min(0)->max(9),
                    'column' => $schema->integer()->min(0)->max(7),
                    'enabled' => $schema->boolean(),
                    'auto_start_dialog' => $schema->boolean(),
                    'auto_start_dialog_range' => $schema->integer()->min(1),
                    'locations' => $schema->array()->items($schema->object([
                        'map_id' => $schema->integer()->min(1),
                        'map_key' => $schema->string(),
                        'x' => $schema->integer()->min(0)->required(),
                        'y' => $schema->integer()->min(0)->required(),
                    ])),
                    'data' => $schema->object([
                        'name' => $schema->string(),
                        'buy_price_percent' => $schema->integer()->min(0)->max(100)->description('create_shop: required percentage of item value paid to a player selling an item.'),
                        'sell_price_percent' => $schema->integer()->min(100)->max(1000)->description('create_shop: required percentage charged when a player buys an item.'),
                        'max_buy_price' => $schema->integer()->min(0)->max(1000000)->description('create_shop: required maximum amount paid for one item sold by a player.'),
                        'binds_items_permanently' => $schema->boolean()->description('create_shop: bind purchased items permanently; defaults to false. Does not change BaseItem attributes.'),
                        'currency_item_id' => $schema->integer()->min(1)->nullable()->description('create_shop: optional existing custom currency BaseItem; null uses ordinary item currencies.'),
                        'currency_item_key' => $schema->string()->description('create_shop: optional custom currency BaseItem created earlier; mutually exclusive with non-null currency_item_id.'),
                        'location_id' => $schema->integer()->min(1)->description('move_npc_location/remove_npc_location: one existing location owned by top-level npc_id. Removal requires only location_id and expected_map_id/expected_x/expected_y.'),
                        'expected_map_id' => $schema->integer()->min(1),
                        'expected_x' => $schema->integer()->min(0),
                        'expected_y' => $schema->integer()->min(0),
                        'map_id' => $schema->integer()->min(1)->description('create_npc_group: map containing all members; move_npc_location: destination map with expected position guards.'),
                        'npc_ids' => $schema->array()->items($schema->integer()->min(1))->min(2)->max(10)->description('create_npc_group: 2–10 existing ungrouped mob NPC IDs, each with one spawn. Use check_mob_group first. Group-only batch; every pair needs a clear line and a path of at most 8 steps.'),
                        'x' => $schema->integer()->min(0),
                        'y' => $schema->integer()->min(0),
                        'expected_src' => $schema->string()->description('Required current map graphic path for update_map_image. Supply image_data_uri with exactly the existing map pixel dimensions.'),
                        'expected_name' => $schema->string()->description('Required current BaseNPC name for rename_base_npc, optional current map name for rename_map. Stale values are rejected.'),
                        'steps' => $schema->array()->items($schema->object([
                            'key' => $schema->string()->description('Required for a step in create_quest.'),
                            'step_id' => $schema->integer()->min(1)->description('Required for a step in patch_quest.'),
                            'name' => $schema->string(),
                            'description' => $schema->string()->nullable()->description('Player-facing text only; this never implements progression.'),
                            'visible_in_quest_list' => $schema->boolean(),
                            'auto_progress' => $schema->object([
                                'type' => $schema->string()->enum(['mobs', 'time'])->required(),
                                'time_seconds' => $schema->integer()->min(1)->description('Required only for type=time.'),
                                'mobs' => $schema->array()->items($schema->object([
                                    'type' => $schema->string()->enum(['base_npc', 'mob_species'])->required(),
                                    'base_npc_id' => $schema->integer()->min(1)->description('Required only for type=base_npc.'),
                                    'mob_species_id' => $schema->integer()->min(1)->description('Required only for type=mob_species.'),
                                    'quantity' => $schema->integer()->min(1)->required(),
                                ])->withoutAdditionalProperties())->description('Required only for type=mobs.'),
                            ])->withoutAdditionalProperties()->nullable()->description('Real automatic step progression. Use mobs for kill objectives and time for timed objectives.'),
                            'auto_advance_next_day' => $schema->boolean(),
                            'auto_advance_to_step_key' => $schema->string()->nullable()->description('create_quest only; requires auto_advance_next_day.'),
                            'auto_advance_to_step_id' => $schema->integer()->min(1)->nullable()->description('patch_quest only; requires auto_advance_next_day.'),
                        ])->withoutAdditionalProperties()),
                        'nodes' => $schema->array()->items($schema->object())->description('Dialog nodes; a shop node may use shop_key for a shop created earlier in this change set. A hotel node may use hotel_key for a hotel created earlier in this change set.'),
                        'edges' => $schema->array()->items($schema->object())->description('Dialog edges.'),
                        'delete_node_ids' => $schema->array()->items($schema->integer()->min(1)),
                        'delete_option_ids' => $schema->array()->items($schema->integer()->min(1)),
                        'delete_edge_ids' => $schema->array()->items($schema->integer()->min(1)),
                        'category' => $schema->string(),
                        'rarity' => $schema->string(),
                        'price' => $schema->integer()->min(0),
                        'currency' => $schema->string(),
                        'period' => $schema->string()->enum(['week', 'month', 'year'])->description('Rental period for create_hotel.'),
                        'expected_room_ids' => $schema->array()->items($schema->integer()->min(1))->description('replace_hotel_rooms: exact current room IDs, required even when empty. Rooms omitted from the replacement are removed; retained doors keep their room IDs.'),
                        'rooms' => $schema->array()->items($schema->object([
                            'transition_id' => $schema->integer()->min(1),
                            'transition_key' => $schema->string(),
                            'item_id' => $schema->integer()->min(1),
                            'item_key' => $schema->string(),
                            'price' => $schema->integer()->min(0)->required(),
                        ])->withoutAdditionalProperties())->description('For each room, supply its inbound transition ID or key and its rental BaseItem ID or key. Price is per period.'),
                        'specific_currency_price' => $schema->integer()->min(0)->nullable(),
                        'attributes' => $schema->object()->nullable(),
                        'attributes_patch' => $schema->object()->nullable(),
                        'remove_attributes' => $schema->array()->items($schema->string()),
                        'attribute_points' => $schema->object()->nullable(),
                        'manual_attribute_points' => $schema->object()->nullable(),
                        'reverse_attributes' => $schema->object()->nullable(),
                        'image_data_uri' => $schema->string(),
                        'outfit' => $schema->object([
                            'image_data_uri' => $schema->string()->description('Attached PNG/GIF outfit sprite sheet (4×4 frames, dimensions divisible by 4, up to 5 MB), as a Base64 data URI.')->required(),
                            'filename' => $schema->string()->description('Original outfit filename.')->required(),
                            'directory' => $schema->string()->description('Existing parent folder relative to img/outfits. Omit for the root.'),
                            'new_directory' => $schema->string()->description('Optional child folder name. The folder is created on apply if missing.'),
                            'duration_minutes' => $schema->integer()->min(0)->description('How long the outfit lasts. Default 0, permanent.'),
                            'cooldown_minutes' => $schema->integer()->min(0)->description('Delay before the item can be used again. Default 2. Use 0 for no delay.'),
                            'uses' => $schema->integer()->min(1)->nullable()->description('Consumable charges. Omit or set null for unlimited uses.'),
                        ])->withoutAdditionalProperties()->description('Only for clone_base_item. This uploads the player outfit on apply and keeps the source item icon. Omit the separate item image_data_uri.'),

                        'collision' => $schema->string()->description('Full row-major collision bit string; exact length width_tiles × height_tiles.'),
                        'blocked_tiles' => $schema->array()->items($schema->object([
                            'x' => $schema->integer()->min(0)->required(),
                            'y' => $schema->integer()->min(0)->required(),
                        ])->withoutAdditionalProperties()),
                        'mode' => $schema->string()->enum(['replace', 'block', 'unblock']),
                        'tiles' => $schema->array()->items($schema->object([
                            'x' => $schema->integer()->min(0)->required(),
                            'y' => $schema->integer()->min(0)->required(),
                        ])->withoutAdditionalProperties()),
                        'level' => $schema->integer()->min(0),
                        'rank' => $schema->string()->enum(['NORMAL', 'ELITE', 'ELITE_II', 'ELITE_III', 'HERO', 'TITAN']),
                        'profession' => $schema->string()->enum(['w', 'p', 'm', 'b', 't', 'h']),
                        'type' => $schema->integer()->enum([0, 4])->description('0 = interactive blocking NPC/MOB; 4 = non-interactive non-blocking decorative layer.'),
                        'facing' => $schema->integer()->min(0)->max(3)->description('Initial direction: 0 south, 1 north, 2 west, 3 east.'),
                        'draw_offset_x' => $schema->integer()->min(-256)->max(256),
                        'draw_offset_y' => $schema->integer()->min(-256)->max(256),
                        'is_aggressive' => $schema->boolean(),
                        'divine_intervention' => $schema->boolean(),
                        'guaranteed_loot' => $schema->boolean(),
                        'destroy_on_level_gap' => $schema->boolean()->description('Required for update_base_npc_loot, optional for attach_item_to_base_npc_loot. false prevents destruction due to player/NPC level gap, not an empty loot roll. Omission on attach uses the item suggestion.'),
                        'expected_destroy_on_level_gap' => $schema->boolean()->description('Required with update_base_npc_loot; actual stored flag read with get_base_npc_loot or get_base_item. Stale values are rejected.'),
                        'expected_guaranteed_loot' => $schema->boolean()->description('Required with update_base_npc. Expected current guaranteed_loot value; stale drafts are rejected.'),
                        'min_respawn_time' => $schema->integer()->min(0)->nullable(),
                        'max_respawn_time' => $schema->integer()->min(0)->nullable(),
                        'source_world' => $schema->string()->description('Source world slug for copy_map_bundle. The top-level world is the destination.'),
                        'map_ids' => $schema->array()->items($schema->integer()->min(1))->description('Explicit source map IDs to copy as one bundle, retaining their IDs.'),
                        'replace_map_ids' => $schema->array()->items($schema->integer()->min(1))
                            ->description('Explicit subset of map_ids already present in the destination. Replaces map assets/settings and all touching transitions; preserves unmapped NPCs after collision validation. Omitting it refuses occupied IDs. Preview and rollback include old data.'),
                        'npc_links' => $schema->array()->items($schema->object([
                            'source_id' => $schema->integer()->min(1)->required(),
                            'target_id' => $schema->integer()->min(1)->required(),
                        ])->withoutAdditionalProperties())
                            ->description('Reuse existing destination NPCs, preserving their IDs, BaseNPC, dialogs and outside placements. Replace only their placements inside the copied map set with the source placements.'),
                        'transition_overrides' => $schema->array()->items($schema->object([
                            'source_id' => $schema->integer()->min(1)->required(),
                            'source_x' => $schema->integer()->min(0),
                            'source_y' => $schema->integer()->min(0),
                            'destination_x' => $schema->integer()->min(0),
                            'destination_y' => $schema->integer()->min(0),
                        ])->withoutAdditionalProperties())
                            ->description('Explicit coordinate corrections for copied source transitions, especially external world entrances. Both endpoints must remain walkable, in bounds and free of NPC/transition conflicts. Does not change key or level requirements.'),
                        'map_links' => $schema->array()
                            ->items($schema->object([
                                'source_id' => $schema->integer()->min(1)->required(),
                                'target_id' => $schema->integer()->min(1)->required(),
                            ]))
                            ->description('Map existing external endpoints, e.g. Nithal. Only mapped external transitions are included.'),
                        'dialog_links' => $schema->array()
                            ->items($schema->object([
                                'source_id' => $schema->integer()->min(1)->required(),
                                'target_id' => $schema->integer()->min(1)->required(),
                            ]))
                            ->description('Map source NPC dialogs to existing target dialogs.'),
                        'item_links' => $schema->array()
                            ->items($schema->object([
                                'source_id' => $schema->integer()->min(1)->required(),
                                'target_id' => $schema->integer()->min(1)->required(),
                            ]))
                            ->description('Map source transition key items to existing target items.'),
                        'source_map_id' => $schema->integer()->min(1)->description('Existing source map for a transition or same-world clone_map.'),
                        'source_map_key' => $schema->string()->description('Temporary source map key for a directed transition.'),
                        'source_x' => $schema->integer()->min(0),
                        'source_y' => $schema->integer()->min(0),
                        'destination_map_id' => $schema->integer()->min(1),
                        'destination_map_key' => $schema->string()->description('Temporary destination map key for a directed transition.'),
                        'destination_x' => $schema->integer()->min(0),
                        'destination_y' => $schema->integer()->min(0),
                        'min_level' => $schema->integer()->min(0)->nullable(),
                        'max_level' => $schema->integer()->min(0)->nullable(),
                        'required_base_item_id' => $schema->integer()->min(1)->nullable(),
                        'required_base_item_key' => $schema->string()->nullable()->description('Temporary key of a BaseItem created earlier in this change set.'),
                    ])->description('Operation payload. Same-world clone_map: name and source_map_id, with explicit transition operations as needed. create_hotel: name, currency, period and rooms. rename_map: top-level map_id and data.name with optional expected_name. New map: name + PNG/JPEG image_data_uri and optional collision/blocked_tiles. Collision patch: mode plus collision or tiles. New BaseNPC: name, image_data_uri, level, rank, category and optional rendering/behavior fields.'),
                ]))
                ->description('Ordered operations. Put create operations before operations that reference their temporary keys. Use @item:key inside dialog item actions.')
                ->required(),
        ];
    }
}
