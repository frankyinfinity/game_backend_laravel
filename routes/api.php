<?php

use Illuminate\Support\Facades\Route;

//Get
Route::get('planets', [App\Http\Controllers\Api\PlanetController::class, 'get']);
Route::get('registration_genes', [App\Http\Controllers\Api\GeneController::class, 'getRegistration']);
Route::get('map/{region_id}', [App\Http\Controllers\Api\MapController::class, 'get']);

//Game (No Auth)
Route::post('/game/login', [App\Http\Controllers\Api\GameController::class, 'login'])->name('game.login');
Route::post('/game/register', [App\Http\Controllers\Api\GameController::class, 'register'])->name('game.register');
Route::post('/game/clear_login', [App\Http\Controllers\Api\GameController::class, 'clearLogin'])->name('game.clear_login');
Route::post('/game/home', [App\Http\Controllers\Api\GameController::class, 'home'])->name('game.home');
Route::post('/game/get_draw_item', [App\Http\Controllers\Api\GameController::class, 'getDrawItem'])->name('game.get_draw_item');
Route::post('/game/select_location_items', [App\Http\Controllers\Api\GameController::class, 'selectLocationItems'])->name('game.select_location_items');
Route::post('/game/star_detail', [App\Http\Controllers\Api\GameController::class, 'starDetail'])->name('game.star_detail');
Route::post('/game/planet_detail', [App\Http\Controllers\Api\GameController::class, 'planetDetail'])->name('game.planet_detail');
Route::post('/game/planet_select', [App\Http\Controllers\Api\GameController::class, 'planetSelect'])->name('game.planet_select');
Route::post('/game/region_confirm', [App\Http\Controllers\Api\GameController::class, 'regionConfirm'])->name('game.region_confirm');
Route::post('/game/close', [App\Http\Controllers\Api\GameController::class, 'close'])->name('game.close');
Route::post('/game/clear', [App\Http\Controllers\Api\GameController::class, 'clear'])->name('game.clear');

Route::group(['prefix' => 'auth'], function () {

  //Auth
  Route::post('register', [App\Http\Controllers\Api\AuthController::class, 'register']);
  Route::post('login', [App\Http\Controllers\Api\AuthController::class, 'login']);
  Route::post('logout', [App\Http\Controllers\Api\AuthController::class, 'logout']);

  //Game (Auth)
  Route::post('/game/set_element_in_map', [App\Http\Controllers\Api\GameController::class, 'setElementInMap'])->name('game.set_element_in_map');
  Route::post('/game/entity/movement', [App\Http\Controllers\Api\GameController::class, 'movement'])->name('game.entity.movement');
  Route::post('/game/entity/get_position', [App\Http\Controllers\Api\GameController::class, 'getPosition'])->name('game.entity.get_position');
  Route::post('/game/entity/update_position', [App\Http\Controllers\Api\GameController::class, 'updateEntityPosition'])->name('game.entity.update_position');
  Route::post('/game/entity/change_map', [App\Http\Controllers\Api\GameController::class, 'changeMap'])->name('game.entity.change_map');
  Route::post('/game/entity/attack_element', [App\Http\Controllers\Api\GameController::class, 'attackElement'])->name('game.entity.attack_element');
  Route::post('/game/entity/division', [App\Http\Controllers\Api\GameController::class, 'division'])->name('game.entity.division');
  Route::post('/game/get_tiles_by_map_detail', [App\Http\Controllers\Api\GameController::class, 'getTilesByMapDetail'])->name('game.get_tiles_by_map_detail');
  Route::post('/game/get_map_detail_details', [App\Http\Controllers\Api\GameController::class, 'getMapDetailDetails'])->name('game.get_map_detail_details');
  Route::post('/game/get_tile_walkable', [App\Http\Controllers\Api\GameController::class, 'getTileWalkable'])->name('game.get_tile_walkable');
  Route::post('/game/get_tile_coordinates', [App\Http\Controllers\Api\GameController::class, 'getTileCoordinates'])->name('game.get_tile_coordinates');
  Route::post('/game/calculate_chimical_element', [App\Http\Controllers\Api\GameController::class, 'calculateChimicalElement'])->name('game.calculate_chimical_element');
  Route::post('/game/consume_chimical_element', [App\Http\Controllers\Api\GameController::class, 'consumeChimicalElement'])->name('game.consume_chimical_element');
  Route::post('/game/player_values/reset', [App\Http\Controllers\Api\GameController::class, 'resetPlayerValues'])->name('game.player_values.reset');
  Route::post('/game/player_values/get', [App\Http\Controllers\Api\GameController::class, 'getPlayerValues'])->name('game.player_values.get');
  Route::post('/game/calculate_score', [App\Http\Controllers\Api\GameController::class, 'calculateScore'])->name('game.calculate_score');
  Route::post('/game/player/recreate_all_containers', [App\Http\Controllers\Api\GameController::class, 'recreateAllPlayerContainers'])->name('game.player.recreate_all_containers');
  Route::post('/game/check_modifier', [App\Http\Controllers\Api\GameController::class, 'checkModifier'])->name('game.check_modifier');
  Route::post('/game/objective/modal_visibility', [App\Http\Controllers\Api\GameController::class, 'setObjectiveModalVisibility'])->name('game.objective.modal_visibility');
  Route::post('/game/objective/start', [App\Http\Controllers\Api\GameController::class, 'startObjective'])->name('game.objective.start');
  Route::post('/game/objective/check', [App\Http\Controllers\Api\GameController::class, 'checkObjective'])->name('game.objective.check');
  Route::post('/game/brain', [App\Http\Controllers\Api\GameController::class, 'brain'])->name('game.brain');
  Route::post('/game/brain_schedule/finish', [App\Http\Controllers\Api\GameController::class, 'finishBrainSchedule'])->name('game.brain_schedule.finish');
  Route::post('/game/brain_flow/finish', [App\Http\Controllers\Api\BrainFlowController::class, 'finish'])->name('game.brain_flow.finish');
  Route::post('/game/brain_flow/paths', [App\Http\Controllers\Api\BrainFlowController::class, 'paths'])->name('game.brain_flow.paths');
  Route::post('/game/brain_flow/path_used', [App\Http\Controllers\Api\BrainFlowController::class, 'pathUsed'])->name('game.brain_flow.path_used');
  Route::post('/game/brain_flow/neuron_state', [App\Http\Controllers\Api\BrainFlowController::class, 'neuronState'])->name('game.brain_flow.neuron_state');
  Route::post('/game/brain_flow/move_candidates', [App\Http\Controllers\Api\BrainFlowController::class, 'moveCandidates'])->name('game.brain_flow.move_candidates');
  Route::post('/game/brain_flow/update_position', [App\Http\Controllers\Api\BrainFlowController::class, 'updatePosition'])->name('game.brain_flow.update_position');
  Route::post('/game/brain_flow/attack', [App\Http\Controllers\Api\BrainFlowController::class, 'attack'])->name('game.brain_flow.attack');
  Route::post('/game/brain_flow/consume', [App\Http\Controllers\Api\BrainFlowController::class, 'consume'])->name('game.brain_flow.consume');
  Route::post('/game/sync_object_cache', [App\Http\Controllers\Api\GameController::class, 'syncObjectCache'])->name('game.sync_object_cache');
  Route::post('/game/entity/check_degradation', [App\Http\Controllers\Api\GameController::class, 'checkEntityDegradation'])->name('game.entity.check_degradation');
  Route::post('/game/element/check_degradation', [App\Http\Controllers\Api\GameController::class, 'checkElementDegradation'])->name('game.element.check_degradation');
  Route::post('/game/entity/apply_consume_effects', [App\Http\Controllers\Api\GameController::class, 'applyConsumeEffects'])->name('game.entity.apply_consume_effects');
    Route::post('/game/element/delete_element_has_position', [App\Http\Controllers\Api\GameController::class, 'deleteElementHasPosition'])->name('game.element.delete_element_has_position');
  Route::post('/game/element/apply_gene_effects', [App\Http\Controllers\Api\GameController::class, 'applyElementGeneEffects'])->name('game.element.apply_gene_effects');
  Route::post('/game/information/update', [App\Http\Controllers\Api\GameController::class, 'updateInformation'])->name('game.information.update');
  Route::post('/game/evolution/save', [App\Http\Controllers\Api\GameController::class, 'evolutionSave'])->name('game.evolution.save');
  Route::post('/game/build_map', [App\Http\Controllers\Api\GameController::class, 'buildMap'])->name('game.build_map');

});
Route::post('/game/websocket_info', [App\Http\Controllers\Api\GameController::class, 'websocketInfo'])->name('game.websocket_info');
Route::post('/game/player/container_data', [App\Http\Controllers\Api\GameController::class, 'getPlayerContainerData'])->name('game.player.container_data');
Route::post('/game/container/action', [App\Http\Controllers\Api\GameController::class, 'containerAction'])->name('game.container.action');
Route::post('/game/alert', [App\Http\Controllers\Api\GameController::class, 'createAlert'])->name('game.alert');
Route::post('/game/player/save_items', [App\Http\Controllers\Api\GameController::class, 'savePlayerItems'])->name('game.player.save_items');
Route::get('/containers/evolution-port/{playerId}', [App\Http\Controllers\ContainerController::class, 'getEvolutionPort'])->name('containers.evolution_port');
Route::get('/timeline-evolution/{playerId}', [App\Http\Controllers\TimelineEvolutionController::class, 'getPlayerTimeline'])->name('timeline_evolution.player');





