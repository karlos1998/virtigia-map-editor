---
name: virtigia-content-authoring
description: Copy Virtigia map bundles across worlds, create or edit Virtigia maps and collisions, BaseNPC definitions from supplied graphics, quests, dialogue graphs, directed map transitions, BaseItems, shop and loot assignments, and placed NPCs; browse visual references; or analyze Retro combat and drops through the Map Editor MCP. Use for world content, routes, graphics, attributes, builds, previewable AI commits, or rollback.
---

# Virtigia Content Authoring

Treat the Map Editor MCP as the source of truth. Never guess record IDs or game-world facts.

## Workflow

1. Call `profile` to confirm the employee identity and available worlds.
2. Use the world named by the user. If none is named, state that you are using `retro` before drafting changes.
3. Call `search_game_content` to resolve every referenced NPC, map, item, shop, quest, and dialog. If results are ambiguous, ask the user which exact result they mean.
4. If the request depends on how a map, item or NPC looks, read [visual-references.md](references/visual-references.md) and call `browse_visual_references` for several relevant examples. Do not infer style from a `src` path alone.
5. Before writing player-facing dialogue, call `get_writing_context` and follow [content-style.md](references/content-style.md).
6. For every quest, read [quest-progress.md](references/quest-progress.md). A description never implements a kill, time, or next-day transition. Before repairing an existing quest, call `get_quest`.
7. For every non-trivial dialog, call `get_dialog_capabilities` and read [dialog-mechanics.md](references/dialog-mechanics.md). Before changing an existing dialog, also call `get_dialog_graph`. Use `patch_dialog`; a shared dialog is intentionally changed for every NPC that uses it and is not a reason to stop.
8. For map creation or collision changes, read [map-authoring.md](references/map-authoring.md). Call `inspect_map` before changing an existing map.
9. For BaseNPC creation or placement, read [base-npcs.md](references/base-npcs.md). A newly authored BaseNPC needs a graphic supplied by the user.
10. For every map-transition request, read [map-transitions.md](references/map-transitions.md) and call `inspect_map_transitions` for every affected map before drafting.
11. Build operations using [change-set-schema.md](references/change-set-schema.md), then call `draft_change_set`.
12. Show the user a compact summary of the validated draft, including map dimensions/collision changes, BaseNPC rendering mode, both transition directions and requirements, and real quest progression conditions. Call `apply_change_set` only after the user explicitly approves that draft.
13. After applying a quest change, call `get_quest` and compare every target ID, quantity, timer and destination with the request. After a map change call `inspect_map`; after a transition change call `inspect_map_transitions` again for both maps. Report the created or changed IDs returned by the server.

### Copy a map bundle across worlds

1. Confirm the source and target worlds and resolve the exact source map IDs. Inspect each map and its transitions, including each existing destination-world endpoint.
2. Draft one `copy_map_bundle` operation with the destination in `world`. In `data`, use `source_world`, `map_ids`, and explicit `map_links` for outside endpoints. Use `dialog_links` and `item_links` when copied NPCs or transitions depend on records in the destination world. See [change-set-schema.md](references/change-set-schema.md).
3. Review `validation.map_bundle` and the warnings with the user. Confirm the copied maps, NPC tiles, entrances and exits, and any omitted links before applying the draft. Existing map and NPC graphics come from the source world.
4. After applying, inspect the copied maps, placements, and both directions of every linked passage in the destination world.

For rollback, call `list_change_sets`, identify the exact commit, and call `revert_change_set` only after confirmation. Rollback may be refused when later manual or AI edits touched the same records.

## BaseItems, shops, loot and quest rewards

For BaseItem work, read [base-items.md](references/base-items.md).

1. Before cloning, scaling or editing, call `get_base_item` and use its exact current fields as the baseline.
2. Before designing or evaluating a new item graphic, read [visual-references.md](references/visual-references.md) and browse several existing items from the same category and a comparable rarity. A wholly new item needs an attached PNG/GIF image exactly 32×32. A clone may reuse the source image unless the user supplies a replacement.
3. Use `attributes_patch` and `remove_attributes` for targeted edits. When asked for a percentage improvement, calculate and show every exact before/after numeric value; preserve unrelated fields.
4. Before assigning to a shop, call `get_shop_inventory`. Select an explicit free position from `0` to `79`; there are 8 columns and 10 rows, and `position = row × 8 + column`.
5. Add shop and BaseNPC loot assignments in the same draft when requested. Reference a newly created item in dialogue rules/actions with `@item:<key>`.
6. Include the item, image, attribute diff, shop slot and loot/reward assignments in the approval summary.
7. For an item that equips an attached outfit, ask which existing item should supply its icon if unspecified. Use `clone_base_item` and `data.outfit` for the supplied 4 × 4 PNG/GIF sprite sheet (up to 5 MB). Use `list_outfit_directories` to resolve a requested folder, or use the root. Show the destination, duration, cooldown (2 minutes by default) and uses (unlimited by default) before applying.

## Retro combat and loot analysis

For a question about defeating an NPC, equipment, skills, or drop probability:

1. Read [retro-combat.md](references/retro-combat.md), then resolve the exact `base_npc_id` with `search_game_content`.
2. Call `inspect_retro_npc` for the real runtime profile after engine multipliers.
3. Call `get_retro_build_options` for each promising profession. Respect the returned skill-point budget, dependencies, required level, and required armament.
4. Use availability filters matching the request. Prefer items with returned, non-admin sources; never invent a source or recommend an item merely because it exists in the database.
5. Compare complete builds, including at least every plausible elemental path. Never choose an element from resistance alone: account for frost SA slowdown and freeze, elemental shields, active skills, legal weapon/off-hand combinations, resources, and the model limitations returned by the engine.
6. Propose a concrete build made only from returned item IDs and skill IDs, then call `simulate_retro_combat`. Iterate or compare professions when the chance is poor.
7. Explain that the returned chance is a Monte Carlo estimate and repeat the engine's reported model warnings. Never call a build "best" when an important advantage depends on an unmodeled mechanic.
8. For loot questions call `analyze_retro_loot`, passing the user's current kills-since-legendary and equipment bonuses when known.

These tools currently support only `retro`. They construct fake characters, items, and kill trackers in memory and never save them to MongoDB.

## Hard boundaries

- Never invent, synthesize, or guess a map/BaseNPC graphic. For newly authored graphics use a user-supplied PNG/JPEG/GIF accepted by [map-authoring.md](references/map-authoring.md) or [base-npcs.md](references/base-npcs.md).
- `place_npc` may use an existing record or a `base_npc_key`/`map_key` created earlier in the same commit.
- A map transition is one direction. Never infer, edit, or delete the return direction without inspecting it and including a separate explicit operation.
- Never delete a transition whose `hotel_room` is non-null. Preserve directional level and item requirements unless the user asked to change them.
- Quests and dialogs may reference existing items or BaseItems created earlier in the same commit through `@item:<key>`.
- Never encode quest mechanics only in `name` or `description`, and never invent fields such as `kill_targets` or `on_complete_step_key`. Use the exact progression schema from [quest-progress.md](references/quest-progress.md).
- Do not guess dialog semantics. Keep option availability in `options[].rules`, branch selection in `edges[].rules`, and copy NPC camera focus from `get_dialog_graph.runtime_context.focus_targets`.
- Never bypass the draft-and-apply flow.
- Never call Retro Engine endpoints directly, read engine credentials or database configuration, inspect a local engine repository for game data, or create local scripts/clients as a fallback. If the required Map Editor MCP tool is missing or fails, stop and report that integration failure.
- Existing dialogue is a tone reference, not text to copy.
