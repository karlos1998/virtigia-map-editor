<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\Virtigia\AnalyzeRetroLootTool;
use App\Mcp\Tools\Virtigia\ApplyChangeSetTool;
use App\Mcp\Tools\Virtigia\BrowseVisualReferencesTool;
use App\Mcp\Tools\Virtigia\CheckMapReachabilityTool;
use App\Mcp\Tools\Virtigia\CheckMobGroupTool;
use App\Mcp\Tools\Virtigia\CheckMobPlacementsTool;
use App\Mcp\Tools\Virtigia\DraftChangeSetTool;
use App\Mcp\Tools\Virtigia\GetBaseItemTool;
use App\Mcp\Tools\Virtigia\GetBaseNpcLootTool;
use App\Mcp\Tools\Virtigia\GetDialogCapabilitiesTool;
use App\Mcp\Tools\Virtigia\GetDialogGraphTool;
use App\Mcp\Tools\Virtigia\GetQuestTool;
use App\Mcp\Tools\Virtigia\GetRetroBuildOptionsTool;
use App\Mcp\Tools\Virtigia\GetShopInventoryTool;
use App\Mcp\Tools\Virtigia\GetWritingContextTool;
use App\Mcp\Tools\Virtigia\InspectMapTool;
use App\Mcp\Tools\Virtigia\InspectMapTransitionsTool;
use App\Mcp\Tools\Virtigia\InspectRetroNpcTool;
use App\Mcp\Tools\Virtigia\ListChangeSetsTool;
use App\Mcp\Tools\Virtigia\ListOutfitDirectoriesTool;
use App\Mcp\Tools\Virtigia\ProfileTool;
use App\Mcp\Tools\Virtigia\RevertChangeSetTool;
use App\Mcp\Tools\Virtigia\SearchGameContentTool;
use App\Mcp\Tools\Virtigia\SimulateRetroCombatTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Virtigia Content Server')]
#[Version('0.14.1')]
#[Instructions('Use only this Map Editor MCP for Virtigia data and actions. Never call Retro Engine directly, read its credentials or database configuration, inspect a local engine repository for game data, or create local API/database clients. If a required MCP tool is unavailable or fails, report the integration failure instead of bypassing it. Use search_game_content to resolve exact records and get_writing_context before writing dialogue. Use browse_visual_references whenever a request depends on the appearance or style of maps, items or NPCs. Inspect several related references and compare recurring palette, silhouette, outlines, lighting, scale, transparency and visual density; do not copy one graphic verbatim and do not claim that viewing references permanently trains the model. Before changing an existing map or its collisions call inspect_map. To answer whether a player can walk to a tile, call check_map_reachability (map_id or exact map_name, x, y, optional level and profession; interaction_radius=1 for talking to an NPC or attacking a mob) and report the reaching entrances, the example path or the reasons and closest reachable tile. Before placing or moving mobs (expowiska) call check_mob_placements with the proposed positions or with suggest.count and an area, then draft place_npc or move_npc_location only for positions it reports as valid; the draft repeats this reachability check and rejects placements that are unreachable or cut off a transition, NPC or entrance. For real combat groups first call check_mob_group with map_id and placed npc_ids. Then use create_npc_group with data.map_id and data.npc_ids in a group-only draft. Every member must be an enabled ungrouped mob with exactly one spawn; every pair needs an unobstructed line through the collision grid and an exact four-neighbour path of at most 8 steps. Never link mobs through walls, diagonal blocked corners or distant detours. Draft and apply repeat this check and stale map/NPC data invalidates the draft. search_game_content reports group_id for verification. MCP refuses moving/removing grouped members and collision edits on maps containing groups; detach the groups or revert their creation first. Collision is one row-major string of exactly width × height characters: 0 is walkable, 1 is blocked, and tile (x,y) uses index y × width + x; rows run left-to-right and then top-to-bottom with no separators. For cross-world copies use draft_change_set with a standalone copy_map_bundle operation, a source_world, exact map_ids and explicit map_links for existing external endpoints. Source assets are copied from storage and the preview shows NPC placements, transitions and unmapped exits. To replace maps already present in the destination, explicitly list exactly those IDs in replace_map_ids (a subset of map_ids); never delete maps to bypass occupied IDs. The preview lists replaced maps and removed transitions. Use npc_links to reuse existing target NPC IDs/dialogs and replace only their placements within the copied map set; unmapped existing NPCs are preserved and must fit the new layout. Use transition_overrides with source transition IDs and explicit source/destination coordinates to adapt external entrances to the destination world. Replacement refuses hotel entrances, existing keyed/level-restricted transitions and unlinked external exits. Review all before/after changes before applying; stale source or target data invalidates the draft. For same-world cloning use clone_map with key and data.name/source_map_id. It copies map settings, graphics and collision into a new map ID; add any NPC placements and directed passages explicitly. Transitions accept source_map_key/destination_map_key and an optional operation key for later references. For a hotel use create_hotel with key, name, currency, period and rooms; each room references its inbound transition_id or transition_key and key BaseItem item_id or item_key, with price per period. Link the dialogue with a hotel node using hotel_key. To replace an existing hotel room list use standalone replace_hotel_rooms with hotel_id and data.expected_room_ids plus data.rooms (existing transition_id, item_id, price; up to 200 rooms, empty clears the list). Retained entrances preserve room IDs, omitted rooms are removed and their old rental keys stop matching. Hotel metadata and dialogs are preserved. A newly authored map requires a supplied final PNG/JPEG whose pixel dimensions are divisible by 32 and no side exceeds 4096 px; never invent its graphic. Before creating, editing, or deleting a map transition call inspect_map_transitions for every affected map. Treat each transition record as one directed edge: a return passage is a separate record, never an inferred flag. Use exact zero-based source and destination coordinates, keep them inside map bounds, preserve per-direction level and item requirements unless asked to change them, and inspect hotel_room before deletion. For a bidirectional passage draft two explicit operations and verify that each direction lands on the other transition tile. Quest descriptions are player-facing text only and never implement progression. Every kill objective must use steps[].auto_progress with type=mobs and exact BaseNPC or mob-species IDs and quantities; every timed objective must use type=time and time_seconds. Order steps so automatic progression leads to the intended next step. Before repairing an existing quest call get_quest, use patch_quest, then call get_quest again after apply and verify every target, quantity and transition. Never invent quest fields such as kill_targets or on_complete_step_key. Before authoring a non-trivial dialog call get_dialog_capabilities. In a profession node, write only the exact enum code (w, p, m, b, t, h) in each option.label, once per code. The editor supplies the display names. Before editing an existing dialog also call get_dialog_graph and use patch_dialog to add or update only the required nodes, options, and edges. Distinguish option.rules (whether an answer is visible/clickable) from edge.rules (which connected branch is selected). Use messageContent for a typed player answer, action_data.focus for camera direction, and the exact node/action/rule schemas returned by get_dialog_capabilities. A dialog shared by multiple NPCs is intentionally changed for all of them and is not a blocker. Preserve existing shop and hotel nodes. Node positions are laid out automatically after a patch. Before cloning or editing a BaseItem call get_base_item and preserve unrelated fields. For a percentage improvement, calculate and show exact before/after values; never guess attribute names. A create_base_item operation requires an attached 32x32 PNG/GIF item icon. For an item that equips an attached outfit, use clone_base_item and data.outfit, with the supplied 4x4 PNG/GIF sprite sheet (max 5 MB). Ask which item to clone if the user did not specify one. Keep its icon. Use list_outfit_directories to resolve a requested folder under img/outfits, or use the root by default, optionally creating a subfolder on apply. Show the selected folder, duration, cooldown (2 minutes by default), and uses (unlimited by default) in the draft summary. Before designing or evaluating a new item image, browse multiple existing items of the same category and rarity. To create a shop use create_shop with key and data.name, buy_price_percent, sell_price_percent, max_buy_price, optional binds_items_permanently (default false) and currency_item_id or currency_item_key. Do not invent extra shop fields or per-slot prices. Use shop_key in later attach_item_to_shop operations and shop dialog nodes to reference the newly created shop. A shop node accepts exactly one shop_id or shop_key; a patch can omit both to preserve its shop. Existing shops require get_shop_inventory before assigning items; new shops start empty. Before assigning an item to an existing shop call get_shop_inventory, choose an explicit free position 0-79 (position = row * 8 + column; 8 columns, 10 rows), and include it in the draft. Use @item:key in quest/dialog actions to reference an item created in the same commit. Before changing an existing loot policy call get_base_npc_loot (available for every world); get_base_item also returns the stored destroy_on_level_gap for every loot source. Use update_base_npc_loot with existing base_npc_id, item_id and data.destroy_on_level_gap plus required boolean expected_destroy_on_level_gap. false prevents destruction due to a player/NPC level gap, not random empty loot rolls or player disposal. This operation updates one existing relation, refuses stale values and supports guarded revert. attach_item_to_base_npc_loot only adds new relations and rejects duplicates. For Retro combat questions, inspect the real BaseNPC, fetch legal and obtainable build options with source filters, propose equipment and a dependency-correct skill allocation, and verify the proposal with simulate_retro_combat; compare multiple professions and elemental builds. Never choose an element from resistance alone: include attack-speed slowdown, freeze, shields, active skills, weapon/off-hand rules and the simulation model limitations. A two-handed weapon or staff cannot be combined with a shield or auxiliary item. Use analyze_retro_loot for current and cumulative drop chances. These analysis tools are read-only and never modify production MongoDB. Default to Retro when the user did not name another world, but include the world in every write. Draft changes first, show the user the validated change set including map-transition directions and requirements, quest progression, dialog routing/actions, item attributes and shop positions, and call apply_change_set only after explicit confirmation. A newly authored BaseNPC requires a supplied PNG/GIF up to 230×230 px; never invent its graphic. PNG is static and GIF animation is played as the whole file, not a directional sprite sheet. To rename an existing BaseNPC use rename_base_npc with base_npc_id and data.name plus required data.expected_name from search_game_content. This changes its shared name only and preserves NPC placements, dialogs, graphics, stats and loot; stale names are rejected and revert is guarded. For an existing BaseNPC use update_base_npc with base_npc_id and data.guaranteed_loot plus required boolean expected_guaranteed_loot. This updates only its global guaranteed-loot flag, is guarded against stale values, and supports revert. It does not scope loot to a quest or dialog; attach the intended item separately. BaseNPC type 0 is interactive and blocks its occupied tile; type 4 is a non-interactive, non-blocking decorative layer. facing is 0 south, 1 north, 2 west, 3 east. A placed NPC may reference an existing BaseNPC or a BaseNPC created earlier in the same commit. To move one existing occurrence use move_npc_location with npc_id and data.location_id, expected_map_id/expected_x/expected_y plus destination map_id/x/y. Resolve the location ID using search_game_content first and inspect the map. This preserves other occurrences and NPC settings, validates walkability and final occupancy, and supports swaps with moved NPC locations or transitions in one change set. To remove only one occurrence use remove_npc_location with npc_id and data.location_id plus expected_map_id/expected_x/expected_y. Resolve the location ID and inspect its map first. It preserves the NPC record, all other occurrences, BaseNPC and dialog, and supports guarded revert. Every applied change is recorded and can be reverted if no later edit conflicts.')]
class VirtigiaContentServer extends Server
{
    public int $defaultPaginationLength = 50;

    protected array $tools = [
        ProfileTool::class,
        SearchGameContentTool::class,
        BrowseVisualReferencesTool::class,
        InspectMapTool::class,
        InspectMapTransitionsTool::class,
        CheckMapReachabilityTool::class,
        CheckMobPlacementsTool::class,
        CheckMobGroupTool::class,
        GetQuestTool::class,
        \App\Mcp\Tools\Virtigia\GetQuestSafetyReportTool::class,
        \App\Mcp\Tools\Virtigia\DraftQuestRepairPlanTool::class,
        \App\Mcp\Tools\Virtigia\GetQuestRepairPlanTool::class,
        GetBaseItemTool::class,
        GetBaseNpcLootTool::class,
        GetShopInventoryTool::class,
        GetDialogCapabilitiesTool::class,
        GetDialogGraphTool::class,
        GetWritingContextTool::class,
        InspectRetroNpcTool::class,
        GetRetroBuildOptionsTool::class,
        SimulateRetroCombatTool::class,
        AnalyzeRetroLootTool::class,
        DraftChangeSetTool::class,
        ApplyChangeSetTool::class,
        ListChangeSetsTool::class,
        ListOutfitDirectoriesTool::class,
        RevertChangeSetTool::class,
    ];

    protected array $resources = [
        //
    ];

    protected array $prompts = [
        //
    ];
}
