<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\Administration\AssetManagerController;
use App\Http\Controllers\Administration\DatabaseDumpController;
use App\Http\Controllers\Administration\QuestAnalysisController;
use App\Http\Controllers\Administration\WorldTemplateController;
use App\Http\Controllers\AiChangeSetController;
use App\Http\Controllers\ApiTokenController;
use App\Http\Controllers\AssetController;
use App\Http\Controllers\AudioController;
use App\Http\Controllers\BaseItemController;
use App\Http\Controllers\BaseItemDuplicateViewController;
use App\Http\Controllers\BaseNpcController;
use App\Http\Controllers\BookController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DialogController;
use App\Http\Controllers\DoorController;
use App\Http\Controllers\HotelController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\MapController;
use App\Http\Controllers\MapTrackCheckpointController;
use App\Http\Controllers\MapTrackController;
use App\Http\Controllers\MobSpeciesController;
use App\Http\Controllers\NpcController;
use App\Http\Controllers\ProblemAssetsController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\QuestController;
use App\Http\Controllers\QuestStepController;
use App\Http\Controllers\QuestWalkthroughController;
use App\Http\Controllers\RenewableMapItemController;
use App\Http\Controllers\RewardCalendarController;
use App\Http\Controllers\SeasonalEventController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\SpecialAttackController;
use App\Http\Middleware\EnsureQuestAnalysisEnabled;
use App\Http\Middleware\HasRole;
use App\Http\Middleware\RemoveWorldTemplateNameFromRouteParameters;
use App\Http\Middleware\SetDynamicModelConnection;
use App\Models\DynamicModel;
use App\Models\Npc;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

// Route::get('/test', function () {
//    $mapModel = (new \App\Models\Map())->setConnectionName('retro');
//    $maps = $mapModel->newQuery()->get();
//    dd($maps);
// });
Route::get('/', function () {
    //    dd('widok glowny w budowie');
    return to_route('dashboard');
})->name('home');

Route::get('login', [LoginController::class, 'show'])->name('login');
Route::get('login/redirect', [LoginController::class, 'redirectToLogin'])->name('login.redirect');
Route::get('login/callback', [LoginController::class, 'handleCallback']);

Route::middleware(['auth'])->group(function () {

    Route::get('locked', [DashboardController::class, 'locked'])->name('locked');

    Route::get('profile', [ProfileController::class, 'show'])->name('profile');
    Route::patch('profile/appearance', [ProfileController::class, 'updateAppearance'])->name('profile.appearance.update');
    Route::get('api-tokens', [ApiTokenController::class, 'index'])->name('api-tokens.index');
    Route::post('api-tokens', [ApiTokenController::class, 'store'])->name('api-tokens.store');
    Route::patch('api-tokens/{apiToken}', [ApiTokenController::class, 'update'])->name('api-tokens.update');
    Route::delete('api-tokens/{apiToken}', [ApiTokenController::class, 'destroy'])->name('api-tokens.destroy');

    Route::post('logout', [LoginController::class, 'logout'])->name('logout');

    Route::middleware(HasRole::class)->group(function () {

        Route
//        ->where(['retro', 'classic'])
            ::middleware([
                SetDynamicModelConnection::class,
                // RemoveWorldTemplateNameFromRouteParameters::class //todo
            ])
                ->group(function () {

                    Route::get('/dashboard', DashboardController::class)->name('dashboard');
                    Route::post('dialog-integrity/refresh', [\App\Http\Controllers\DialogIntegrityController::class, 'refresh'])->name('dialog-integrity.refresh');
                    Route::get('quest-safety', [\App\Http\Controllers\QuestSafetyController::class, 'index'])->name('quest-safety.index');
                    Route::middleware(EnsureQuestAnalysisEnabled::class)->group(function () {
                        Route::get('quest-audit-batches/{batch}', [\App\Http\Controllers\QuestAuditBatchController::class, 'progress'])->whereUuid('batch')->name('quest-audit-batches.progress');
                        Route::post('quest-audit-batches/{batch}/resume', [\App\Http\Controllers\QuestAuditBatchController::class, 'resume'])->whereUuid('batch')->name('quest-audit-batches.resume');
                        Route::post('quest-safety/issues/{issue}/repair', [\App\Http\Controllers\QuestRepairPlanController::class, 'store'])->whereNumber('issue')->name('quest-repairs.store');
                        Route::get('quest-repairs/{plan}', [\App\Http\Controllers\QuestRepairPlanController::class, 'show'])->whereNumber('plan')->name('quest-repairs.show');
                        Route::post('quest-repairs/{plan}/simulate', [\App\Http\Controllers\QuestRepairPlanController::class, 'simulate'])->whereNumber('plan')->name('quest-repairs.simulate');
                        Route::post('quest-repairs/{plan}/approve', [\App\Http\Controllers\QuestRepairPlanController::class, 'approve'])->whereNumber('plan')->name('quest-repairs.approve');
                        Route::post('quest-repairs/{plan}/apply', [\App\Http\Controllers\QuestRepairPlanController::class, 'apply'])->whereNumber('plan')->name('quest-repairs.apply');
                        Route::post('quest-repairs/{plan}/revoke', [\App\Http\Controllers\QuestRepairPlanController::class, 'revoke'])->whereNumber('plan')->name('quest-repairs.revoke');
                        Route::post('quest-safety/scan', [\App\Http\Controllers\QuestSafetyController::class, 'scan'])->name('quest-safety.scan');
                        Route::patch('quest-safety/issues/{issue}', [\App\Http\Controllers\QuestSafetyController::class, 'update'])->whereNumber('issue')->name('quest-safety.issues.update');
                        Route::post('quests/{quest}/safety', [\App\Http\Controllers\QuestSafetyController::class, 'quest'])->name('quests.safety.scan');
                    });
                    Route::post('dialogs/{dialog}/integrity', [\App\Http\Controllers\DialogIntegrityController::class, 'dialog'])->name('dialogs.integrity.refresh');
                    Route::get('ai-change-sets', [AiChangeSetController::class, 'index'])->name('ai-change-sets.index');
                    Route::get('ai-change-sets/{aiChangeSet}', [AiChangeSetController::class, 'show'])->name('ai-change-sets.show');
                    Route::get('mcp-analytics', \App\Http\Controllers\McpAnalyticsController::class)->name('mcp-analytics.index');
                    Route::post('ai-change-sets/{aiChangeSet}/revert', [AiChangeSetController::class, 'revert'])->name('ai-change-sets.revert');

                    // todo - trzbea to pogrupowac...
                    Route::get('dialogs', [DialogController::class, 'index'])->name('dialogs.index');
                    Route::post('dialogs', [DialogController::class, 'store'])->name('dialogs.store');
                    Route::get('dialogs/search', [DialogController::class, 'search'])->name('dialogs.search');
                    Route::get('dialogs/{dialog}', [DialogController::class, 'show'])->name('dialogs.show');
                    Route::get('dialogs/{dialog}/debug', [DialogController::class, 'debug'])->name('dialogs.debug');
                    Route::get('dialogs/{dialog}/references', [DialogController::class, 'references'])->name('dialogs.references');
                    Route::patch('dialogs/{dialog}/edges/{dialogEdge}', [DialogController::class, 'retargetEdge'])->name('dialogs.edges.retarget');
                    Route::patch('dialogs/{dialog}', [DialogController::class, 'update'])->name('dialogs.update');
                    Route::delete('dialogs/{dialog}', [DialogController::class, 'destroy'])->name('dialogs.destroy');
                    Route::post('dialogs/{dialog}/copy', [DialogController::class, 'copyDialog'])->name('dialogs.copy');
                    Route::withoutMiddleware(ValidateCsrfToken::class)->group(function () {
                        Route::post('dialogs/{dialog}/layout-nodes', [DialogController::class, 'layoutNodes'])->name('dialogs.layout-nodes');
                        Route::post('dialogs/{dialog}/nodes', [DialogController::class, 'addNode'])->name('dialogs.nodes.store');
                        Route::post('dialogs/{dialog}/nodes/import-json', [DialogController::class, 'addNodeFromJson'])->name('dialogs.nodes.import-json');
                        Route::patch('dialogs/{dialog}/nodes/{dialogNode}', [DialogController::class, 'updateNode'])->name('dialogs.nodes.update');
                        Route::delete('dialogs/{dialog}/nodes/{dialogNode}', [DialogController::class, 'destroyNode'])->name('dialogs.nodes.destroy');
                        Route::post('dialogs/{dialog}/nodes/{dialogNode}', [DialogController::class, 'moveNode'])->name('dialogs.nodes.move');
                        Route::post('dialogs/{dialog}/edges', [DialogController::class, 'addEdge'])->name('dialogs.edges.store');
                        Route::delete('dialogs/{dialog}/edges/{dialogEdge}', [DialogController::class, 'destroyEdge'])->name('dialogs.edges.destroy');
                        Route::post('dialogs/{dialog}/nodes/{dialogNode}/options', [DialogController::class, 'addOption'])->name('dialogs.nodes.options.store');
                        Route::post('dialogs/{dialog}/nodes/{dialogNode}/options/order', [DialogController::class, 'updateOptionsOrder'])->name('dialogs.nodes.options.order');
                        Route::patch('dialogs/{dialog}/nodes/{dialogNode}/options/{dialogNodeOption}', [DialogController::class, 'updateOption'])->name('dialogs.nodes.options.update');
                        Route::delete('dialogs/{dialog}/nodes/{dialogNode}/options/{dialogNodeOption}', [DialogController::class, 'destroyOption'])->name('dialogs.nodes.options.destroy');
                        Route::patch('dialog/{dialog}/nodes/{dialogNode}/action', [DialogController::class, 'updateAction'])->name('dialogs.nodes.action.update');
                        Route::put('dialog/{dialog}/nodes/{dialogNode}/shop', [DialogController::class, 'assignShop'])->name('dialogs.nodes.shop.assign');
                        Route::put('dialog/{dialog}/nodes/{dialogNode}/hotel', [DialogController::class, 'assignHotel'])->name('dialogs.nodes.hotel.assign');
                        Route::patch('dialogs/{dialog}/nodes/{dialogNode}/start-edges', [DialogController::class, 'updateStartNodeEdges'])->name('dialogs.nodes.start-edges.update');
                        Route::post('dialogs/{dialog}/nodes/{dialogNode}/copy', [DialogController::class, 'copyNode'])->name('dialogs.nodes.copy');
                    });

                    Route::get('web-api/dialog-counters', [\App\Http\Controllers\DialogCounterController::class, 'indexJson'])->name('web-api.dialog-counters.index');
                    Route::get('dialog-counters', [\App\Http\Controllers\DialogCounterController::class, 'index'])->name('dialog-counters.index');
                    Route::get('dialog-counters/create', [\App\Http\Controllers\DialogCounterController::class, 'create'])->name('dialog-counters.create');
                    Route::post('dialog-counters', [\App\Http\Controllers\DialogCounterController::class, 'store'])->name('dialog-counters.store');
                    Route::get('dialog-counters/{dialogCounter}/edit', [\App\Http\Controllers\DialogCounterController::class, 'edit'])->name('dialog-counters.edit');
                    Route::patch('dialog-counters/{dialogCounter}', [\App\Http\Controllers\DialogCounterController::class, 'update'])->name('dialog-counters.update');
                    Route::delete('dialog-counters/{dialogCounter}', [\App\Http\Controllers\DialogCounterController::class, 'destroy'])->name('dialog-counters.destroy');
                    Route::get('map-tracks', [MapTrackController::class, 'index'])->name('map-tracks.index');
                    Route::get('map-tracks/create', [MapTrackController::class, 'create'])->name('map-tracks.create');
                    Route::post('map-tracks', [MapTrackController::class, 'store'])->name('map-tracks.store');
                    Route::get('map-tracks/{mapTrack}/edit', [MapTrackController::class, 'edit'])->name('map-tracks.edit');
                    Route::patch('map-tracks/{mapTrack}', [MapTrackController::class, 'update'])->name('map-tracks.update');
                    Route::delete('map-tracks/{mapTrack}', [MapTrackController::class, 'destroy'])->name('map-tracks.destroy');
                    Route::post('map-tracks/{mapTrack}/checkpoints', [MapTrackCheckpointController::class, 'store'])->name('map-tracks.checkpoints.store');
                    Route::patch('map-tracks/{mapTrack}/checkpoints/{checkpoint}', [MapTrackCheckpointController::class, 'update'])->name('map-tracks.checkpoints.update');
                    Route::patch('map-tracks/{mapTrack}/checkpoints/{checkpoint}/move', [MapTrackCheckpointController::class, 'move'])->name('map-tracks.checkpoints.move');
                    Route::delete('map-tracks/{mapTrack}/checkpoints/{checkpoint}', [MapTrackCheckpointController::class, 'destroy'])->name('map-tracks.checkpoints.destroy');
                    Route::get('seasonal-events', [SeasonalEventController::class, 'index'])->name('seasonal-events.index');
                    Route::get('seasonal-events/{seasonalEvent}', [SeasonalEventController::class, 'show'])->name('seasonal-events.show');
                    Route::get('web-api/seasonal-events', [SeasonalEventController::class, 'indexJson'])->name('web-api.seasonal-events.index');
                    Route::post('seasonal-events', [SeasonalEventController::class, 'store'])->name('seasonal-events.store');
                    Route::patch('seasonal-events/{seasonalEvent}', [SeasonalEventController::class, 'update'])->name('seasonal-events.update');
                    Route::delete('seasonal-events/{seasonalEvent}', [SeasonalEventController::class, 'destroy'])->name('seasonal-events.destroy');

                    Route::get('maps/create', [MapController::class, 'create'])->name('maps.create');
                    Route::post('maps', [MapController::class, 'store'])->name('maps.store');

                    Route::get('maps/search', [MapController::class, 'search'])->name('maps.search');
                    Route::get('maps', [MapController::class, 'index'])->name('maps.index');
                    Route::get('minimap', [MapController::class, 'world'])->name('maps.world');
                    Route::post('minimap/regenerate', [MapController::class, 'regenerateWorldMinimap'])->name('maps.world.regenerate');
                    Route::get('web-api/minimap', [MapController::class, 'worldMinimapData'])->name('web-api.minimap.index');
                    Route::post('web-api/minimap/nodes', [MapController::class, 'addWorldMinimapNode'])->name('web-api.minimap.nodes.store');
                    Route::patch('web-api/minimap/nodes/{node}', [MapController::class, 'updateWorldMinimapNodePosition'])->name('web-api.minimap.nodes.update');
                    Route::delete('web-api/minimap/nodes/{node}', [MapController::class, 'deleteWorldMinimapNode'])->name('web-api.minimap.nodes.destroy');
                    Route::get('maps/{map}/data', [MapController::class, 'getMapData'])->name('maps.data');
                    Route::get('maps/{map}/preview-data', [MapController::class, 'getPreviewData'])->name('maps.preview-data');
                    Route::get('maps/{map}', [MapController::class, 'show'])->name('maps.show');

                    Route::get('respawn-points', [\App\Http\Controllers\RespawnPointController::class, 'index'])->name('respawn-points.index');
                    Route::post('respawn-points', [\App\Http\Controllers\RespawnPointController::class, 'store'])->name('respawn-points.store');
                    Route::patch('respawn-points/{respawnPoint}', [\App\Http\Controllers\RespawnPointController::class, 'update'])->name('respawn-points.update');
                    Route::delete('respawn-points/{respawnPoint}', [\App\Http\Controllers\RespawnPointController::class, 'destroy'])->name('respawn-points.destroy');

                    // Spawn Points routes
                    Route::get('spawn-points', [\App\Http\Controllers\SpawnPointController::class, 'index'])->name('spawn-points.index');
                    Route::post('spawn-points', [\App\Http\Controllers\SpawnPointController::class, 'store'])->name('spawn-points.store');
                    Route::patch('spawn-points/{spawnPoint}', [\App\Http\Controllers\SpawnPointController::class, 'update'])->name('spawn-points.update');
                    Route::post('spawn-points/set-default-for-missing', [\App\Http\Controllers\SpawnPointController::class, 'setDefaultForMissing'])->name('spawn-points.set-default-for-missing');

                    Route::get('world-info', [\App\Http\Controllers\WorldInfoController::class, 'index'])->name('world-info.index');
                    Route::post('world-info/base-npcs/guaranteed-loot/preview', [\App\Http\Controllers\WorldInfoController::class, 'previewBulkGuaranteedLoot'])->name('world-info.base-npcs.guaranteed-loot.preview');
                    Route::patch('world-info/base-npcs/guaranteed-loot', [\App\Http\Controllers\WorldInfoController::class, 'applyBulkGuaranteedLoot'])->name('world-info.base-npcs.guaranteed-loot.apply');
                    Route::patch('maps/bulk/city', [MapController::class, 'bulkUpdateCity'])->name('maps.bulk.city');
                    Route::get('maps/{map}/city-related', [MapController::class, 'relatedCityMaps'])->name('maps.city.related');
                    Route::patch('maps/{map}/parent', [MapController::class, 'updateParent'])->name('maps.update.parent');
                    Route::patch('maps/{map}/city', [MapController::class, 'updateCity'])->name('maps.update.city');
                    Route::patch('maps/{map}/cols', [MapController::class, 'updateCol'])->name('maps.update.col');
                    Route::patch('maps/{map}/clear-collisions', [MapController::class, 'clearCollisions'])->name('maps.clear.collisions');
                    Route::patch('maps/{map}/water', [MapController::class, 'updateWater'])->name('maps.update.water');
                    Route::patch('maps/{map}/name', [MapController::class, 'updateName'])->name('maps.update.name');
                    Route::patch('maps/{map}/pvp', [MapController::class, 'updatePvp'])->name('maps.update.pvp');
                    Route::patch('maps/{map}/group', [MapController::class, 'updateMapGroup'])->name('maps.update.group');
                    Route::patch('maps/{map}/battleground', [MapController::class, 'updateBattleground'])->name('maps.update.battleground');
                    Route::patch('maps/{map}/battleground2', [MapController::class, 'updateBattleground2'])->name('maps.update.battleground2');
                    Route::patch('maps/{map}/weather-settings', [MapController::class, 'updateWeatherSettings'])->name('maps.update.weather-settings');
                    Route::patch('maps/{map}/battleground3', [MapController::class, 'updateBattleground3'])->name('maps.update.battleground3');
                    Route::patch('maps/{map}/respawn-point', [MapController::class, 'updateRespawnPoint'])->name('maps.update.respawn-point');
                    Route::post('maps/{map}/image', [MapController::class, 'updateImage'])->name('maps.update.image');
                    Route::delete('maps/{map}', [MapController::class, 'destroy'])->name('maps.destroy');
                    Route::post('maps/{map}/copy', [MapController::class, 'copy'])->name('maps.copy');
                    Route::patch('maps/{map}/clear-water', [MapController::class, 'clearWater'])->name('maps.clear.water');
                    Route::post('maps/{map}/renewable-items', [RenewableMapItemController::class, 'store'])->name('maps.renewable-items.store');
                    Route::delete('maps/{map}/renewable-items/{renewableItem}', [RenewableMapItemController::class, 'destroy'])->name('maps.renewable-items.destroy');
                    Route::patch('maps/{map}/teleport-locked', [MapController::class, 'updateTeleportLocked'])->name('maps.update.teleport-locked');
                    Route::patch('maps/{map}/grouping-locked', [MapController::class, 'updateGroupingLocked'])->name('maps.update.grouping-locked');
                    Route::patch('maps/{map}/internal', [MapController::class, 'updateInternal'])->name('maps.update.internal');

                    Route::get('base-items', [BaseItemController::class, 'index'])->name('base-items.index');
                    Route::get('base-items/create', [BaseItemController::class, 'create'])->name('base-items.create');
                    Route::post('base-items', [BaseItemController::class, 'store'])->name('base-items.store');
                    Route::patch('base-items/bulk/description', [BaseItemController::class, 'bulkUpdateDescription'])->name('base-items.bulk.description.update');
                    Route::post('base-items/bulk/base-npc-loots', [BaseItemController::class, 'bulkAttachToBaseNpcLoots'])->name('base-items.bulk.base-npc-loots.attach');
                    Route::post('base-items/bulk/shop-items', [BaseItemController::class, 'bulkAttachToShop'])->name('base-items.bulk.shop-items.attach');
                    Route::delete('base-items/bulk/relations', [BaseItemController::class, 'bulkDetachRelations'])->name('base-items.bulk.relations.detach');
                    Route::patch('base-items/bulk/properties', [BaseItemController::class, 'bulkUpdate'])->name('base-items.bulk.properties.update');
                    Route::post('base-items/{baseItem}/copy', [BaseItemController::class, 'copy'])->name('base-items.copy');
                    Route::delete('base-items/{baseItem}', [BaseItemController::class, 'delete'])->name('base-items.delete');
                    Route::patch('base-items/{baseItem}', [BaseItemController::class, 'update'])->name('base-items.update');
                    Route::patch('base-items/{baseItem}/image', [BaseItemController::class, 'updateImage'])->name('base-items.image.update');
                    Route::patch('base-items/{baseItem}/pet-image', [BaseItemController::class, 'updatePetImage'])->name('base-items.pet-image.update');
                    Route::get('base-items/search', [BaseItemController::class, 'search'])->name('base-items.search');
                    Route::get('base-items/duplicates', [BaseItemDuplicateViewController::class, 'index'])->name('base-items.duplicates.index');
                    Route::get('base-items/{baseItem}', [BaseItemController::class, 'show'])->name('base-items.show');
                    Route::get('base-items/{baseItem}/edit', [BaseItemController::class, 'edit'])->name('base-items.edit');
                    Route::patch('base-items/{baseItem}/attributes', [BaseItemController::class, 'updateAttributes'])->name('base-items.attributes.update');
                    Route::post('base-items/{baseItem}/attribute-reverse/preview', [BaseItemController::class, 'previewAttributeReverse'])->name('base-items.attribute-reverse.preview');
                    Route::patch('base-items/{baseItem}/attribute-reverse', [BaseItemController::class, 'confirmAttributeReverse'])->name('base-items.attribute-reverse.confirm');
                    Route::get('books', [BookController::class, 'index'])->name('books.index');
                    Route::post('books', [BookController::class, 'store'])->name('books.store');
                    Route::get('books/search', [BookController::class, 'search'])->name('books.search');
                    Route::get('books/{book}/fetch', [BookController::class, 'fetch'])->name('books.fetch');
                    Route::get('books/preview/base-npcs', [BookController::class, 'previewBaseNpcs'])->name('books.preview.base-npcs');
                    Route::get('books/preview/base-items', [BookController::class, 'previewBaseItems'])->name('books.preview.base-items');
                    Route::get('books/{book}', [BookController::class, 'show'])->name('books.show');
                    Route::patch('books/{book}', [BookController::class, 'update'])->name('books.update');

                    Route::get('audios', [AudioController::class, 'index'])->name('audios.index');
                    Route::post('audios', [AudioController::class, 'store'])->name('audios.store');
                    Route::get('audios/search', [AudioController::class, 'search'])->name('audios.search');
                    Route::get('audios/{audio}/fetch', [AudioController::class, 'fetch'])->name('audios.fetch');
                    Route::get('audios/{audio}', [AudioController::class, 'show'])->name('audios.show');
                    Route::patch('audios/{audio}', [AudioController::class, 'update'])->name('audios.update');

                    Route::get('npcs', [NpcController::class, 'index'])->name('npcs.index');
                    Route::patch('npcs/bulk/properties', [NpcController::class, 'bulkUpdate'])->name('npcs.bulk.update');
                    Route::get('npcs/search-hero', [NpcController::class, 'searchHero'])->name('npcs.search-hero');
                    Route::get('npcs/{npc}', [NpcController::class, 'show'])->name('npcs.show');
                    Route::patch('npcs/{npc}/tags', [NpcController::class, 'updateTags'])->name('npcs.tags.update');
                    Route::patch('npcs/{npc}', [NpcController::class, 'update'])->name('npcs.update');
                    Route::post('npcs/{npc}/dialogs/create-and-assign', [NpcController::class, 'createAndAssignDialog'])->name('npcs.dialogs.create-and-assign');
                    Route::patch('npcs/{npc}/toggle-enabled', [NpcController::class, 'toggleEnabled'])->name('npcs.toggle-enabled');
                    Route::patch('npcs/{npc}/locations/{npcLocation}', [NpcController::class, 'updateLocation'])->name('npcs.update.location');

                    Route::post('npcs', [NpcController::class, 'store'])->name('npcs.store');
                    Route::post('npcs/{npc}/locations', [NpcController::class, 'storeLocation'])->name('npcs.locations.store');
                    Route::delete('npcs/{npc}/locations/{npcLocation}', [NpcController::class, 'destroyLocation'])->name('npcs.locations.destroy');

                    Route::delete('npcs/{npc}/group-detach', [NpcController::class, 'detachGroup'])->name('npcs.group.detach');
                    Route::post('npcs/group/add', [NpcController::class, 'addToGroup'])->name('npcs.group.add');
                    Route::post('npcs/group/create', [NpcController::class, 'createGroup'])->name('npcs.group.create');

                    Route::get('shops', [ShopController::class, 'index'])->name('shops.index');
                    Route::post('shops', [ShopController::class, 'store'])->name('shops.store');
                    Route::get('shops/search', [ShopController::class, 'search'])->name('shops.search');
                    Route::get('shops/{shop}', [ShopController::class, 'show'])->name('shops.show');
                    Route::patch('shops/{shop}', [ShopController::class, 'update'])->name('shops.update');
                    Route::post('shops/{shop}/items', [ShopController::class, 'addItem'])->name('shops.items.store');
                    Route::delete('shops/{shop}/items/{position}', [ShopController::class, 'destroyItem'])->name('shops.items.destroy');
                    Route::post('shops/{shop}/toggle-binds-items-permanently', [ShopController::class, 'toggleBindsItemsPermanently'])->name('shops.toggle-binds-items-permanently');

                    Route::get('hotels', [HotelController::class, 'index'])->name('hotels.index');
                    Route::get('hotels/create', [HotelController::class, 'create'])->name('hotels.create');
                    Route::post('hotels', [HotelController::class, 'store'])->name('hotels.store');
                    Route::get('hotels/search', [HotelController::class, 'search'])->name('hotels.search');
                    Route::get('hotels/{hotel}', [HotelController::class, 'show'])->name('hotels.show');
                    Route::patch('hotels/{hotel}', [HotelController::class, 'update'])->name('hotels.update');
                    Route::delete('hotels/{hotel}', [HotelController::class, 'destroy'])->name('hotels.destroy');
                    Route::post('hotels/{hotel}/rooms', [HotelController::class, 'storeRoom'])->name('hotels.rooms.store');
                    Route::patch('hotels/{hotel}/rooms/{hotelRoom}', [HotelController::class, 'updateRoom'])->name('hotels.rooms.update');
                    Route::delete('hotels/{hotel}/rooms/{hotelRoom}', [HotelController::class, 'destroyRoom'])->name('hotels.rooms.destroy');

                    // Quest routes
                    Route::get('quests', [QuestController::class, 'index'])->name('quests.index');
                    Route::post('quests', [QuestController::class, 'store'])->name('quests.store');
                    Route::get('quests/search', [QuestController::class, 'search'])->name('quests.search');
                    Route::get('quests/{quest}', [QuestController::class, 'show'])->name('quests.show');
                    Route::get('quests/{quest}/steps', [QuestController::class, 'getSteps'])->name('quests.steps');
                    Route::get('quests/{quest}/walkthrough', [QuestWalkthroughController::class, 'show'])->name('quests.walkthrough');
                    Route::post('quests/{quest}/walkthrough', [QuestWalkthroughController::class, 'regenerate'])->name('quests.walkthrough.regenerate');
                    Route::patch('quests/{quest}/walkthrough/visibility', [QuestWalkthroughController::class, 'updateVisibility'])->name('quests.walkthrough.visibility');
                    Route::patch('quests/{quest}', [QuestController::class, 'update'])->name('quests.update');
                    Route::patch('quests/{quest}/seasonal-events', [QuestController::class, 'syncSeasonalEvents'])->name('quests.seasonal-events.sync');
                    Route::delete('quests/{quest}', [QuestController::class, 'destroy'])->name('quests.destroy');

                    // Reward calendars (kalendarze nagród z przypisanymi dniami)
                    Route::get('reward-calendars', [RewardCalendarController::class, 'index'])->name('reward-calendars.index');
                    Route::post('reward-calendars', [RewardCalendarController::class, 'store'])->name('reward-calendars.store');
                    Route::get('reward-calendars/{rewardCalendar}', [RewardCalendarController::class, 'show'])->name('reward-calendars.show');
                    Route::patch('reward-calendars/{rewardCalendar}', [RewardCalendarController::class, 'update'])->name('reward-calendars.update');
                    Route::delete('reward-calendars/{rewardCalendar}', [RewardCalendarController::class, 'destroy'])->name('reward-calendars.destroy');
                    Route::post('reward-calendars/{rewardCalendar}/days', [RewardCalendarController::class, 'storeDay'])->name('reward-calendars.days.store');
                    Route::patch('reward-calendars/{rewardCalendar}/days/{rewardCalendarDay}', [RewardCalendarController::class, 'updateDay'])->name('reward-calendars.days.update');
                    Route::delete('reward-calendars/{rewardCalendar}/days/{rewardCalendarDay}', [RewardCalendarController::class, 'destroyDay'])->name('reward-calendars.days.destroy');
                    // Quest Step routes
                    Route::post('quests/{quest}/steps', [QuestStepController::class, 'store'])->name('quests.steps.store');
                    Route::patch('quests/{quest}/steps/{step}', [QuestStepController::class, 'update'])->name('quests.steps.update');
                    Route::delete('quests/{quest}/steps/{step}', [QuestStepController::class, 'destroy'])->name('quests.steps.destroy');
                    Route::get('quest-steps/{step}', [QuestStepController::class, 'show'])->name('quest.steps.show');

                    Route::get('base-npcs/forum-generator/create', [BaseNpcController::class, 'createForumGenerator'])->name('base-npcs.forum-generator.create');

                    /**
                     * Generowanie template z npc dla forum
                     */
                    Route::get('base-npcs/forum-generator', [BaseNpcController::class, 'forumGenerator'])->name('base-npcs.forum-generator');

                    Route::get('base-npcs', [BaseNpcController::class, 'index'])->name('base-npcs.index');
                    Route::get('base-npcs/create-advanced', [BaseNpcController::class, 'createAdvanced'])->name('base-npcs.create-advanced');
                    Route::get('base-npcs/create', [BaseNpcController::class, 'create'])->name('base-npcs.create');
                    Route::get('base-npcs/search', [BaseNpcController::class, 'search'])->name('base-npcs.search');
                    Route::get('base-npcs/search-hero', [BaseNpcController::class, 'searchHero'])->name('base-npcs.search-hero');
                    Route::get('mob-species', [MobSpeciesController::class, 'index'])->name('mob-species.index');
                    Route::get('mob-species/search', [MobSpeciesController::class, 'search'])->name('mob-species.search');
                    Route::post('mob-species', [MobSpeciesController::class, 'store'])->name('mob-species.store');
                    Route::get('mob-species/{mobSpecies}', [MobSpeciesController::class, 'show'])->name('mob-species.show');
                    Route::post('mob-species/{mobSpecies}/base-npcs', [MobSpeciesController::class, 'attachBaseNpc'])->name('mob-species.base-npcs.attach');
                    Route::delete('mob-species/{mobSpecies}/base-npcs/{baseNpc}', [MobSpeciesController::class, 'detachBaseNpc'])->name('mob-species.base-npcs.detach');

                    Route::get('base-npcs/{baseNpc}', [BaseNpcController::class, 'show'])->name('base-npcs.show');

                    Route::patch('base-npcs/{baseNpc}/image', [BaseNpcController::class, 'updateImage'])->name('base-npcs.image.update');

                    Route::post('base-npcs/{baseNpc}/loots', [BaseNpcController::class, 'attachLoot'])->name('base-npcs.loots.attach');
                    Route::post('base-npcs/{baseNpc}/loots/from-base-npc', [BaseNpcController::class, 'attachLootsFromBaseNpc'])->name('base-npcs.loots.attach-from-base-npc');
                    Route::patch('base-npcs/{baseNpc}/loots/{loot}', [BaseNpcController::class, 'updateLoot'])->name('base-npcs.loots.update');
                    Route::delete('base-npcs/{baseNpc}/loots/{loot}', [BaseNpcController::class, 'detachLoot'])->name('base-npcs.loots.detach');
                    Route::patch('base-npcs/{baseNpc}/guaranteed', [BaseNpcController::class, 'toggleGuaranteed'])->name('base-npcs.guaranteed.toggle');
                    Route::get('web-api/base-npcs', [BaseNpcController::class, 'indexJson'])->name('web-api.base-npcs.index');
                    Route::post('base-npcs/advanced', [BaseNpcController::class, 'store'])->name('base-npcs.store');
                    Route::post('base-npcs', [BaseNpcController::class, 'storeSimple'])->name('base-npcs.store-simple');
                    Route::delete('base-npcs/{baseNpc}', [BaseNpcController::class, 'destroy'])->name('base-npcs.destroy');
                    Route::patch('base-npcs/{baseNpc}', [BaseNpcController::class, 'update'])->name('base-npcs.update');
                    Route::patch('base-npcs/{baseNpc}/draw-offset', [BaseNpcController::class, 'updateDrawOffset'])->name('base-npcs.draw-offset.update');
                    Route::patch('base-npcs/{baseNpc}/mob-species', [BaseNpcController::class, 'syncMobSpecies'])->name('base-npcs.mob-species.sync');
                    Route::patch('base-npcs/{baseNpc}/seasonal-events', [BaseNpcController::class, 'syncSeasonalEvents'])->name('base-npcs.seasonal-events.sync');

                    // Special Attacks routes for base-npcs
                    Route::get('base-npcs/{baseNpc}/special-attacks', [BaseNpcController::class, 'listSpecialAttacks'])->name('base-npcs.special-attacks.index');
                    Route::post('base-npcs/{baseNpc}/special-attacks', [BaseNpcController::class, 'attachSpecialAttack'])->name('base-npcs.special-attacks.attach');
                    Route::delete('base-npcs/{baseNpc}/special-attacks/{specialAttack}', [BaseNpcController::class, 'detachSpecialAttack'])->name('base-npcs.special-attacks.detach');

                    // Routes for merging base NPCs
                    Route::post('base-npcs/{sourceBaseNpc}/transfer-npcs', [BaseNpcController::class, 'transferNpcs'])->name('base-npcs.transfer-npcs');
                    Route::post('base-npcs/{baseNpc}/convert-to-layer', [BaseNpcController::class, 'convertToLayer'])->name('base-npcs.convert-to-layer');
                    Route::post('base-npcs/{baseNpc}/revert-from-layer', [BaseNpcController::class, 'revertFromLayer'])->name('base-npcs.revert-from-layer');
                    Route::patch('base-npcs/{baseNpc}/layer-depth', [BaseNpcController::class, 'updateLayerDepth'])->name('base-npcs.layer-depth.update');

                    Route::get('special-attacks', [SpecialAttackController::class, 'index'])->name('special-attacks.index');
                    Route::get('special-attacks/create', [SpecialAttackController::class, 'create'])->name('special-attacks.create');
                    Route::post('special-attacks', [SpecialAttackController::class, 'store'])->name('special-attacks.store');
                    Route::get('special-attacks/{specialAttack}', [SpecialAttackController::class, 'show'])->name('special-attacks.show');
                    Route::get('special-attacks/{specialAttack}/edit', [SpecialAttackController::class, 'edit'])->name('special-attacks.edit');
                    Route::patch('special-attacks/{specialAttack}', [SpecialAttackController::class, 'update'])->name('special-attacks.update');
                    Route::delete('special-attacks/{specialAttack}', [SpecialAttackController::class, 'destroy'])->name('special-attacks.destroy');
                    Route::get('web-api/special-attacks', [SpecialAttackController::class, 'indexJson'])->name('web-api.special-attacks.index');
                    Route::get('web-api/special-attacks/search', [SpecialAttackController::class, 'search'])->name('web-api.special-attacks.search');

                    Route::get('assets/base-npcs/search', [AssetController::class, 'searchNpcs'])->name('assets.base-npcs.search');
                    Route::get('assets/outfits/search', [AssetController::class, 'searchOutfits'])->name('assets.outfits.search');
                    Route::get('assets/outfits/directories', [AssetController::class, 'outfitDirectories'])->name('assets.outfits.directories.index');
                    Route::post('assets/outfits/directories', [AssetController::class, 'createOutfitDirectory'])->name('assets.outfits.directories.store');
                    Route::post('assets/outfits/uploads', [AssetController::class, 'uploadOutfit'])->name('assets.outfits.upload');
                    Route::get('assets/sign-url', [AssetController::class, 'signUrl'])->name('assets.sign-url');

                    Route::post('doors', [DoorController::class, 'store'])->name('doors.store');
                    Route::get('maps/{map}/doors', [DoorController::class, 'byMap'])->name('doors.by-map');
                    Route::patch('doors/{door}/move', [DoorController::class, 'move'])->name('doors.move');
                    Route::patch('doors/{door}/level', [DoorController::class, 'updateLevel'])->name('doors.level.update');
                    Route::patch('doors/{door}/required-item', [DoorController::class, 'updateRequiredItem'])->name('doors.required-item.update');
                    Route::delete('doors/{door}', [DoorController::class, 'destroy'])->name('doors.destroy');

                    Route::get('titan-doors', [DoorController::class, 'titanDoors'])->name('titan-doors.index');
                    Route::post('doors/update-level-restrictions', [DoorController::class, 'updateLevelRestrictions'])->name('doors.update-level-restrictions');

                    Route::get('renewable-items', [RenewableMapItemController::class, 'index'])->name('renewable-items.index');
                    Route::get('/problem-assets', [ProblemAssetsController::class, 'index'])->name('problem-assets.index');
                    Route::patch('/problem-assets/base-items/{baseItem}/suggested-price', [ProblemAssetsController::class, 'applySuggestedPrice'])->name('problem-assets.apply-suggested-price');

                });

        Route::get('activity-logs', [ActivityLogController::class, 'index'])->name('activity-logs.index');
        Route::prefix('administration')
            ->name('administration.')
            ->middleware(HasRole::class.':administrator')
            ->group(function () {
                Route::get('quest-analysis', [QuestAnalysisController::class, 'index'])->name('quest-analysis.index');
                Route::patch('quest-analysis', [QuestAnalysisController::class, 'update'])->name('quest-analysis.update');
                Route::prefix('assets')->name('assets.')->group(function () {
                    Route::get('/', [AssetManagerController::class, 'index'])->name('index');
                    Route::get('listing', [AssetManagerController::class, 'listing'])->name('listing');
                    Route::get('preview', [AssetManagerController::class, 'preview'])->name('preview');
                    Route::get('thumbnail', [AssetManagerController::class, 'thumbnail'])->name('thumbnail');
                    Route::get('download', [AssetManagerController::class, 'download'])->name('download');
                    Route::post('directories', [AssetManagerController::class, 'createDirectory'])->name('directories.store');
                    Route::post('uploads', [AssetManagerController::class, 'upload'])->name('uploads.store');
                    Route::get('operations', [AssetManagerController::class, 'operations'])->name('operations.index');
                    Route::post('operations', [AssetManagerController::class, 'startOperation'])->name('operations.store');
                    Route::get('operations/{operation}/download', [AssetManagerController::class, 'downloadArchive'])
                        ->whereUuid('operation')->name('operations.download');
                });
                Route::get('database-dumps', [DatabaseDumpController::class, 'index'])->name('database-dumps.index');
                Route::post('database-dumps/{world}', [DatabaseDumpController::class, 'start'])->name('database-dumps.start');
                Route::get('database-dumps/{world}/status', [DatabaseDumpController::class, 'status'])->name('database-dumps.status');
                Route::get('database-dumps/{world}/{dump}/download', [DatabaseDumpController::class, 'download'])->name('database-dumps.download');
                Route::get('world-templates', [WorldTemplateController::class, 'index'])->name('world-templates.index');
                Route::post('world-templates', [WorldTemplateController::class, 'store'])->name('world-templates.store');
                Route::post('world-templates/{template}/updates', [\App\Http\Controllers\Administration\WorldTemplateUpdateController::class, 'store'])->name('world-template-updates.store');
                Route::post('world-templates/{template}/migrations', [\App\Http\Controllers\Administration\WorldTemplateUpdateController::class, 'migrate'])->name('world-template-updates.migrate');
                Route::get('world-template-updates/{update}', [\App\Http\Controllers\Administration\WorldTemplateUpdateController::class, 'show'])->name('world-template-updates.show');
                Route::get('world-template-updates/{update}/changes', [\App\Http\Controllers\Administration\WorldTemplateUpdateController::class, 'changes'])->name('world-template-updates.changes');
                Route::get('world-template-updates/{update}/changes/{row}', [\App\Http\Controllers\Administration\WorldTemplateUpdateController::class, 'detail'])->whereNumber('row')->name('world-template-updates.detail');
                Route::post('world-template-updates/{update}/approve', [\App\Http\Controllers\Administration\WorldTemplateUpdateController::class, 'approve'])->name('world-template-updates.approve');
            });
        Route::get('users', [\App\Http\Controllers\UsersController::class, 'index'])->name('users.index');
        Route::get('users/{user}', [\App\Http\Controllers\UsersController::class, 'show'])->name('users.show');
        Route::get('/batches', [\App\Http\Controllers\BatchesController::class, 'index'])->name('batches.index');

    });

    Route::get('user-me', function () {
        dd(auth()->user());
    });

});

Route::get('debug-stats/characters', fn () => \Inertia\Inertia::render('DebugStats/Characters'));
Route::get('debug-stats/base-npcs', fn () => \Inertia\Inertia::render('DebugStats/BaseNpcs'));
Route::get('debug-stats/api/characters', function () {
    $request = Http::get('https://virtigia-engine.letscode.it/debug-stats/characters?profession='.request()->get('profession'));

    return $request->json();
});
Route::get('debug-stats/api/base-npcs', function () {
    $request = Http::get('https://virtigia-engine.letscode.it/debug-stats/base-npcs?rank='.request()->get('rank').'&profession='.request()->get('profession'));

    return $request->json();
});

Route::get('go-to-test', function () {
    Auth::getSession()->put('world', 'test');
    Auth::user()?->update(['last_world' => 'test']);

    return response()->redirectTo('/');
});

Route::get('go-to-classic', function () {
    Auth::getSession()->put('world', 'classic');
    Auth::user()?->update(['last_world' => 'classic']);

    return response()->redirectTo('/');
});

Route::post('switch-world', [\App\Http\Controllers\WorldController::class, 'switchWorld'])->name('switch-world');

Route::get('search', [\App\Http\Controllers\SearchController::class, 'search'])->name('search');

Route::get('npcs-without-locations', function () {
    Npc::setGlobalConnection('retro');
    $output = Npc::doesntHave('locations')->get();
    dd($output->map(fn ($npc) => [$npc->id, $npc->base->name])->toArray());
    //    Npc::doesntHave('locations')->delete();
});

// Route::get('debug-api/maps', function() {
//    \App\Models\Map::setGlobalConnection('retro');
//    return response()->json(\App\Models\Map::get(['id', 'name']));
// });
//
// Route::get('debug/path', function() {
//    DynamicModel::setGlobalConnection('retro');
//    foreach(\App\Models\Map::whereNull('respawn_point_id')->get() as $map) {
//        dispatch(new FindNearestRespForMap($map));
//    }
// //    dispatch_sync(new FindNearestRespForMap(\App\Models\Map::find(10)));
// });
