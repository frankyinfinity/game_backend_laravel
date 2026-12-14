<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;

use App\Custom\Draw\Primitive\Circle;
use App\Custom\Draw\Primitive\Rectangle;
use App\Custom\Draw\Primitive\Image;
use App\Custom\Manipulation\ObjectCache;
use App\Custom\Manipulation\ObjectClear;
use App\Custom\Manipulation\ObjectCode;
use App\Custom\Manipulation\ObjectDraw;
use App\Models\DrawRequest;
use App\Models\Player;
use App\Models\User;
use App\Models\Gene;
use App\Models\Tile;
use App\Models\Element;
use App\Models\BirthRegion;
use App\Models\BirthRegionDetail;
use App\Models\BirthRegionDetailData;
use App\Models\ElementHasTile;
use App\Models\BirthClimate;
use App\Models\FamilyTile;
use App\Jobs\CalculateChimicalElementJob;
use App\Jobs\ConsumeChimicalElementJob;
use App\Jobs\EvolutionSaveJob;
use App\Models\GeneratorChimicalElement;
use App\Models\ElementHasPosition;
use App\Models\ElementHasPositionScore;
use App\Models\ElementHasPositionInformation;
use App\Models\Entity;
use App\Models\Container;
use App\Services\DockerContainerService;
use App\Services\EntityCreationService;
use App\Services\BrainFlowRunner;
use App\Models\Genome;
use App\Models\EntityInformation;
use App\Models\ElementHasGene;
use App\Models\Score;
use App\Models\ElementHasScore;
use App\Models\PlayerHasScore;
use App\Models\TargetPlayer;
use App\Models\TargetLinkPlayer;
use App\Models\PhasePlayer;
use App\Models\PhaseColumnPlayer;
use App\Models\AgePlayer;
use App\Models\PlayerValue;
use App\Models\EntityChimicalElement;
use App\Models\PlayerRuleChimicalElement;
use App\Models\PlayerModifier;
use App\Models\ElementModifier;
use App\Models\ElementHasPositionChimicalElement;
use App\Models\ElementHasPositionRuleChimicalElement;
use App\Custom\Draw\Primitive\Square;
use App\Custom\Draw\Primitive\Text;
use App\Custom\Draw\Complex\GridDraw;
use App\Custom\Draw\Complex\TemplateGridDraw;
use App\Custom\Draw\Complex\TabDraw;
use App\Custom\Draw\Complex\StarSystemDraw;
use App\Custom\Draw\Complex\ScrollViewportDraw;
use App\Models\Star;
use App\Models\Planet;
use App\Models\Region;
use App\Models\Map;
use App\Custom\Draw\Complex\BarGeneDraw;
use App\Custom\Draw\Primitive\MultiLine;
use App\Custom\Manipulation\ObjectUpdate;
use App\Custom\Draw\Complex\ElementDraw;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use App\Custom\Draw\Complex\Form\InputDraw;
use App\Custom\Draw\Complex\Form\SelectDraw;
use App\Custom\Action\ActionForm;
use App\Custom\Draw\Complex\ButtonDraw;
use App\Custom\Draw\Complex\AppbarDraw;
use App\Custom\Colors;
use App\Custom\Draw\Complex\Table\TableDraw;
use App\Custom\Draw\Complex\Table\TableHeadDraw;
use App\Custom\Draw\Complex\Table\TableCellDraw;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use App\Helper\Helper;
use function GuzzleHttp\json_encode;
use App\Jobs\GenerateMapJob;
use App\Jobs\StopElementHasPositionContainersJob;
use App\Jobs\StopPlayerContainersJob;
use App\Custom\Draw\Complex\EntityDraw;
use App\Services\BrainScheduleService;
use App\Services\ObjectiveService;
use App\Custom\Draw\Support\ScrollGroup;

class GameController extends Controller
{

    public function login(Request $request)
    {
        ini_set('memory_limit', '-1');

        $playerId = $request->player_id;
        $player = Player::find($playerId);

        $requestId = Str::uuid()->toString();
        $sessionId = 'init_session_id';

        // Use the cache system
        ObjectCache::buffer($sessionId);
        $drawItems = [];

        // Clear all existing elements before drawing
        $existingObjects = ObjectCache::all($sessionId);
        foreach ($existingObjects as $uid => $object) {
            $objectClear = new ObjectClear($uid, $sessionId);
            $drawItems[] = $objectClear->get();
        }
        ObjectCache::clear($sessionId);

        $x = 25;
        $y = 25;
        $widthInput = 400;
        $heightInput = 50;

        $inputEmail = new InputDraw(Str::random(20), $sessionId);
        $inputEmail->setName('email');
        $inputEmail->setRequired(true);
        $inputEmail->setTitle('Email');
        $inputEmail->setOrigin($x, $y);
        $inputEmail->setSize($widthInput, $heightInput);
        $inputEmail->setBorderThickness(2);
        $inputEmail->setBorderColor(Colors::DARK_GRAY);
        $inputEmail->setTitleColor(Colors::BLACK);
        $inputEmail->setBackgroundColor(Colors::WHITE);
        $inputEmail->setBoxIconColor(Colors::LIGHT_GRAY);
        $inputEmail->setBoxIconTextColor(Colors::BLACK);
        $inputEmail->build();

        //Input Password
        $y += 100;

        $inputPassword = new InputDraw(Str::random(20), $sessionId);
        $inputPassword->setName('password');
        $inputPassword->setRequired(true);
        $inputPassword->setTitle('Password');
        $inputPassword->setOrigin($x, $y);
        $inputPassword->setSize($widthInput, $heightInput);
        $inputPassword->setBorderThickness(2);
        $inputPassword->setBorderColor(Colors::DARK_GRAY);
        $inputPassword->setTitleColor(Colors::BLACK);
        $inputPassword->setBackgroundColor(Colors::WHITE);
        $inputPassword->setBoxIconColor(Colors::LIGHT_GRAY);
        $inputPassword->setBoxIconTextColor(Colors::BLACK);
        $inputPassword->build();

        //Button
        $y += 100;

        $submitButton = new ButtonDraw(Str::random(20) . '_submit_button');
        $submitButton->setSize($widthInput, $heightInput);
        $submitButton->setOrigin($x, $y);
        $submitButton->setString('Accedi');
        $submitButton->setColorButton(Colors::BLUE);
        $submitButton->setColorString(Colors::WHITE);
        $submitButton->setTextFontSize(22);
        $submitButton->build();

        //Form
        $form = new ActionForm();
        $form->setInput($inputEmail);
        $form->setInput($inputPassword);
        $form->setUrlRequest(url('/api/game/login'));
        $form->setSubmitFunction(resource_path('js/function/login/on_submit_login.blade.php'));
        $form->setButton($submitButton);

        //Get all
        $listItems = $inputEmail->getDrawItems();
        foreach ($listItems as $listItem) {
            $objectDraw = new ObjectDraw($listItem, $sessionId);
            $drawItems[] = $objectDraw->get();
        }

        $listItems = $inputPassword->getDrawItems();
        foreach ($listItems as $listItem) {
            $objectDraw = new ObjectDraw($listItem, $sessionId);
            $drawItems[] = $objectDraw->get();
        }

        $listItems = $submitButton->getDrawItems();
        foreach ($listItems as $listItem) {
            $objectDraw = new ObjectDraw($listItem->buildJson(), $sessionId);
            $drawItems[] = $objectDraw->get();
        }

        $y += 75;

        $registerButton = new ButtonDraw(Str::random(20) . '_register_button');
        $registerButton->setSize($widthInput, $heightInput);
        $registerButton->setOrigin($x, $y);
        $registerButton->setString('Registrazione');
        $registerButton->setColorButton(Colors::RED);
        $registerButton->setColorString(Colors::WHITE);
        $registerButton->setTextFontSize(22);

        $jsPathOnClickRegister = resource_path('js/function/login/on_click_register.blade.php');
        $jsContentOnClickRegister = file_get_contents($jsPathOnClickRegister);
        $jsContentOnClickRegister = Helper::setCommonJsCode($jsContentOnClickRegister, Str::random(20));
        $registerButton->setOnClick($jsContentOnClickRegister);

        $registerButton->build();

        //Get all
        $listItems = $registerButton->getDrawItems();
        foreach ($listItems as $listItem) {
            $objectDraw = new ObjectDraw($listItem->buildJson(), $sessionId);
            $drawItems[] = $objectDraw->get();
        }

        //Flush to cache
        ObjectCache::flush($sessionId);

        // Dispatch event
        DrawRequest::query()->create([
            'session_id' => $sessionId,
            'request_id' => $requestId,
            'player_id' => $playerId,
            'items' => json_encode($drawItems),
        ]);

        return response()->json(['success' => true]);

    }

    public function register(Request $request)
    {
        ini_set('memory_limit', '-1');

        $playerId = $request->player_id;
        $player = Player::find($playerId);

        $requestId = Str::uuid()->toString();
        $sessionId = 'init_session_id';

        // Use the cache system
        ObjectCache::buffer($sessionId);
        $drawItems = [];

        // Clear all existing elements before drawing
        $existingObjects = ObjectCache::all($sessionId);
        foreach ($existingObjects as $uid => $object) {
            $objectClear = new ObjectClear($uid, $sessionId);
            $drawItems[] = $objectClear->get();
        }
        ObjectCache::clear($sessionId);

        $x = 25;
        $y = 25;
        $widthInput = 400;
        $heightInput = 50;
        $oldX = $x;

        $request = \Illuminate\Http\Request::create('/api/planets', 'GET');
        $kernel = app()->make(\Illuminate\Contracts\Http\Kernel::class);
        $response = $kernel->handle($request);
        $responseBody = json_decode($response->getContent(), true);
        $planets = $responseBody['planets'] ?? [];

        //Input Name
        $inputName = new InputDraw(Str::random(20), $sessionId);
        $inputName->setName('name');
        $inputName->setRequired(true);
        $inputName->setTitle('Nome');
        $inputName->setOrigin($x, $y);
        $inputName->setSize($widthInput, $heightInput);
        $inputName->setBorderThickness(2);
        $inputName->setBorderColor(Colors::DARK_GRAY);
        $inputName->setTitleColor(Colors::BLACK);
        $inputName->setBackgroundColor(Colors::WHITE);
        $inputName->setBoxIconColor(Colors::LIGHT_GRAY);
        $inputName->setBoxIconTextColor(Colors::BLACK);
        $inputName->build();

        //Input Email
        $x += $widthInput + ($widthInput / 10);
        $inputEmail = new InputDraw(Str::random(20), $sessionId);
        $inputEmail->setName('email');
        $inputEmail->setRequired(true);
        $inputEmail->setTitle('Email');
        $inputEmail->setOrigin($x, $y);
        $inputEmail->setSize($widthInput, $heightInput);
        $inputEmail->setBorderThickness(2);
        $inputEmail->setBorderColor(Colors::DARK_GRAY);
        $inputEmail->setTitleColor(Colors::BLACK);
        $inputEmail->setBackgroundColor(Colors::WHITE);
        $inputEmail->setBoxIconColor(Colors::LIGHT_GRAY);
        $inputEmail->setBoxIconTextColor(Colors::BLACK);
        $inputEmail->build();

        //Input Password
        $x += $widthInput + ($widthInput / 10);
        $inputPassword = new InputDraw(Str::random(20), $sessionId);
        $inputPassword->setName('password');
        $inputPassword->setRequired(true);
        $inputPassword->setTitle('Password');
        $inputPassword->setOrigin($x, $y);
        $inputPassword->setSize($widthInput, $heightInput);
        $inputPassword->setBorderThickness(2);
        $inputPassword->setBorderColor(Colors::DARK_GRAY);
        $inputPassword->setTitleColor(Colors::BLACK);
        $inputPassword->setBackgroundColor(Colors::WHITE);
        $inputPassword->setBoxIconColor(Colors::LIGHT_GRAY);
        $inputPassword->setBoxIconTextColor(Colors::BLACK);
        $inputPassword->build();

        //Input Name Specie
        $x = $oldX;
        $y += $heightInput + ($heightInput);
        $inputNameSpecie = new InputDraw(Str::random(20), $sessionId);
        $inputNameSpecie->setName('name_specie');
        $inputNameSpecie->setRequired(true);
        $inputNameSpecie->setTitle('Nome Specie');
        $inputNameSpecie->setOrigin($x, $y);
        $inputNameSpecie->setSize($widthInput, $heightInput);
        $inputNameSpecie->setBorderThickness(2);
        $inputNameSpecie->setBorderColor(Colors::DARK_GRAY);
        $inputNameSpecie->setTitleColor(Colors::BLACK);
        $inputNameSpecie->setBackgroundColor(Colors::WHITE);
        $inputNameSpecie->setBoxIconColor(Colors::LIGHT_GRAY);
        $inputNameSpecie->setBoxIconTextColor(Colors::BLACK);
        $inputNameSpecie->build();

        //Input Tile I
        $x += $widthInput + ($widthInput / 10);
        $inputTileI = new InputDraw(Str::random(20), $sessionId);
        $inputTileI->setName('tile_i');
        $inputTileI->setRequired(true);
        $inputTileI->setTitle('Tile I');
        $inputTileI->setOrigin($x, $y);
        $inputTileI->setSize($widthInput, $heightInput);
        $inputTileI->setBorderThickness(2);
        $inputTileI->setBorderColor(Colors::DARK_GRAY);
        $inputTileI->setTitleColor(Colors::BLACK);
        $inputTileI->setBackgroundColor(Colors::WHITE);
        $inputTileI->setBoxIconColor(Colors::LIGHT_GRAY);
        $inputTileI->setBoxIconTextColor(Colors::BLACK);
        $inputTileI->setType(InputDraw::TYPE_NUMBER);
        $inputTileI->build();

        //Input Tile J
        $x += $widthInput + ($widthInput / 10);
        $inputTileJ = new InputDraw(Str::random(20), $sessionId);
        $inputTileJ->setName('tile_j');
        $inputTileJ->setRequired(true);
        $inputTileJ->setTitle('Tile J');
        $inputTileJ->setOrigin($x, $y);
        $inputTileJ->setSize($widthInput, $heightInput);
        $inputTileJ->setBorderThickness(2);
        $inputTileJ->setBorderColor(Colors::DARK_GRAY);
        $inputTileJ->setTitleColor(Colors::BLACK);
        $inputTileJ->setBackgroundColor(Colors::WHITE);
        $inputTileJ->setBoxIconColor(Colors::LIGHT_GRAY);
        $inputTileJ->setBoxIconTextColor(Colors::BLACK);
        $inputTileJ->setType(InputDraw::TYPE_NUMBER);
        $inputTileJ->build();

        //Select Planet
        $x = $oldX;
        $y += $heightInput + ($heightInput);
        $selectPlanet = new SelectDraw(Str::random(20), $sessionId);
        $selectPlanet->setName('birth_planet_id');
        $selectPlanet->setOptions($planets);
        $selectPlanet->setOptionId('id');
        $selectPlanet->setOptionText('name');
        $selectPlanet->setOptionShowDisplay(2);
        $selectPlanet->setRequired(true);
        $selectPlanet->setTitle('Pianeta');
        $selectPlanet->setOrigin($x, $y);
        $selectPlanet->setSize($widthInput, $heightInput);
        $selectPlanet->setBorderThickness(2);
        $selectPlanet->setBorderColor(Colors::DARK_GRAY);
        $selectPlanet->setTitleColor(Colors::BLACK);
        $selectPlanet->setBackgroundColor(Colors::WHITE);
        $selectPlanet->setBoxIconColor(Colors::LIGHT_GRAY);
        $selectPlanet->setBoxIconTextColor(Colors::BLACK);
        $selectPlanet->setOnChange(resource_path('js/function/entity/on_change_planet.blade.php'), [
            '__x__' => $x,
            '__y__' => $y,
            '__width_input__' => $widthInput,
            '__height_input__' => $heightInput,
            '__name_input_uid__' => $inputName->getUid(),
            '__email_input_uid__' => $inputEmail->getUid(),
            '__password_input_uid__' => $inputPassword->getUid(),
            '__name_specie_input_uid__' => $inputNameSpecie->getUid(),
            '__tile_i_input_uid__' => $inputTileI->getUid(),
            '__tile_j_input_uid__' => $inputTileJ->getUid(),
            '__planet_select_uid__' => $selectPlanet->getUid(),
        ]);
        $selectPlanet->build();

        $listItems = $inputName->getDrawItems();
        foreach ($listItems as $listItem) {
            $objectDraw = new ObjectDraw($listItem, $sessionId);
            $drawItems[] = $objectDraw->get();
        }

        $listItems = $inputEmail->getDrawItems();
        foreach ($listItems as $listItem) {
            $objectDraw = new ObjectDraw($listItem, $sessionId);
            $drawItems[] = $objectDraw->get();
        }

        $listItems = $inputPassword->getDrawItems();
        foreach ($listItems as $listItem) {
            $objectDraw = new ObjectDraw($listItem, $sessionId);
            $drawItems[] = $objectDraw->get();
        }

        $listItems = $inputNameSpecie->getDrawItems();
        foreach ($listItems as $listItem) {
            $objectDraw = new ObjectDraw($listItem, $sessionId);
            $drawItems[] = $objectDraw->get();
        }

        $listItems = $inputTileI->getDrawItems();
        foreach ($listItems as $listItem) {
            $objectDraw = new ObjectDraw($listItem, $sessionId);
            $drawItems[] = $objectDraw->get();
        }

        $listItems = $inputTileJ->getDrawItems();
        foreach ($listItems as $listItem) {
            $objectDraw = new ObjectDraw($listItem, $sessionId);
            $drawItems[] = $objectDraw->get();
        }

        $listItems = $selectPlanet->getDrawItems();
        foreach ($listItems as $listItem) {
            $objectDraw = new ObjectDraw($listItem, $sessionId);
            $drawItems[] = $objectDraw->get();
        }

        $y += 125;

        $loginButton = new ButtonDraw('register_login_button');
        $loginButton->setSize($widthInput, $heightInput);
        $loginButton->setOrigin($x, $y);
        $loginButton->setString('Torna al Login');
        $loginButton->setColorButton(Colors::RED);
        $loginButton->setColorString(Colors::WHITE);
        $loginButton->setTextFontSize(22);

        $jsPathOnClickLogin = resource_path('js/function/login/on_click_login.blade.php');
        $jsContentOnClickLogin = file_get_contents($jsPathOnClickLogin);
        $jsContentOnClickLogin = Helper::setCommonJsCode($jsContentOnClickLogin, Str::random(20));
        $loginButton->setOnClick($jsContentOnClickLogin);

        $loginButton->build();

        //Get all
        $listItems = $loginButton->getDrawItems();
        foreach ($listItems as $listItem) {
            $objectDraw = new ObjectDraw($listItem->buildJson(), $sessionId);
            $drawItems[] = $objectDraw->get();
        }

        // Flush to cache
        ObjectCache::flush($sessionId);

        // Dispatch event
        DrawRequest::query()->create([
            'session_id' => $sessionId,
            'request_id' => $requestId,
            'player_id' => $playerId,
            'items' => json_encode($drawItems),
        ]);

        return response()->json(['success' => true]);

    }

    public function clearLogin(Request $request)
    {
        ini_set('memory_limit', '-1');

        $playerId = $request->player_id;
        $player = Player::find($playerId);

        $requestId = Str::uuid()->toString();
        $sessionId = $request->session_id;

        // Use the cache system
        ObjectCache::buffer($sessionId);
        $drawItems = [];

        // Clear all existing elements before drawing
        $existingObjects = ObjectCache::all($sessionId);
        foreach ($existingObjects as $uid => $object) {
            $objectClear = new ObjectClear($uid, $sessionId);
            $drawItems[] = $objectClear->get();
        }
        ObjectCache::clear($sessionId);

        // Flush to cache
        ObjectCache::flush($sessionId);

        $newPlayer = Player::find($request->new_player_id);
        $newSessionId = Helper::generateSessionIdPlayer($newPlayer);

        return response()->json(['success' => true, 'session_id' => $newSessionId]);

    }

    public function home(Request $request)
    {
        ini_set('memory_limit', '-1');
        GenerateMapJob::dispatch($request->all());
        return response()->json(['success' => true]);
    }

    public function getDrawItem(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');

        $items = [];
        $drawRequest = DrawRequest::query()
            ->where('session_id', $request->session_id)
            ->where('request_id', $request->request_id)
            ->where('player_id', $request->player_id)
            ->first();

        if ($drawRequest !== null) {
            $items = $drawRequest->items ?? [];
            if (is_string($items)) {
                $items = json_decode($items, true) ?? [];
            }
            $drawRequest->delete();
        }

        return response()->json(['success' => true, 'items' => $items]);

    }

    /**
     * Endpoint di test per il form della SelectLocationDraw: logga debug e restituisce ok.
     */
    public function testLocationDebug(Request $request): \Illuminate\Http\JsonResponse
    {
        $raw = $request->input('field_location_json');
        $payload = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : []);

        Log::debug('[TestLocationDebug] payload ricevuto', [
            'all' => $request->all(),
            'location_json' => $raw,
            'parsed' => $payload,
        ]);

        $playerId = $payload['player_id'] ?? null;
        $starId = $payload['star_id'] ?? null;
        $planetId = $payload['planet_id'] ?? null;
        $regionId = $payload['region_id'] ?? null;

        if (!$playerId || !$planetId) {
            return response()->json([
                'success' => false,
                'debug' => true,
                'error' => 'player_id e planet_id sono obbligatori',
                'received' => $request->all(),
            ]);
        }

        $planet = Planet::find($planetId);
        if (!$planet) {
            return response()->json([
                'success' => false,
                'debug' => true,
                'error' => 'Pianeta non trovato',
                'planet_id' => $planetId,
            ]);
        }

        $star = $starId ? Star::find($starId) : null;

        // Crea il record Map
        $map = new Map();
        $map->player_id = (int) $playerId;
        $map->grid_width = (int) ($planet->planet_region_width ?? 0);
        $map->grid_height = (int) ($planet->planet_region_height ?? 0);
        $map->json_star = $star ? $star->toArray() : null;
        $map->json_planet = $planet->toArray();
        $map->image = '';
        $map->save();

        // Clona l'immagine unica del pianeta (planet_maps/{planet_id}.png) sul disk map_image
        $sourcePath = Storage::disk('planet_maps')->path($planet->id . '.png');
        $filename = $map->id . '.png';
        $destPath = Storage::disk('map_image')->path($filename);

        if (is_file($sourcePath)) {
            if (!is_dir(dirname($destPath))) {
                mkdir(dirname($destPath), 0755, true);
            }
            copy($sourcePath, $destPath);
            $map->image = $filename;
            $map->save();
        } else {
            Log::warning('[TestLocationDebug] immagine pianeta non trovata', ['path' => $sourcePath]);
        }

        Log::debug('[TestLocationDebug] map creata', [
            'map_id' => $map->id,
            'image' => $map->image,
        ]);

        return response()->json([
            'success' => true,
            'debug' => true,
            'map_id' => $map->id,
            'image' => $map->image,
            'received' => $request->all(),
        ]);
    }

    /**
     * Items da disegnare per la SelectLocationDraw.
     * GridDraw a sinistra: una riga per ogni stella che ha almeno un pianeta
     * in stato COMPLETED (ultimo stato), con cerchio colorato + nome.
     * Le coordinate dei draw items sono relative al viewport della modal
     * (il renderer JS le offsetta con scroll_viewport_left/top).
     */
    public function selectLocationItems(Request $request): \Illuminate\Http\JsonResponse
    {
        // Stelle con almeno un pianeta COMPLETED
        $stars = Star::query()
            ->whereHas('zones.zonePlanets.planet', function ($q) {
                $q->where('state', Planet::STATE_COMPLETED);
            })
            ->get();

        // Cerchio con il colore della stella (colonna star.rgb, formato "r,g,b")
        $elementData = [];
        foreach ($stars as $index => $star) {
            $rgb = array_map('intval', explode(',', (string) $star->rgb));
            $circleColor = count($rgb) === 3
                ? (($rgb[0] << 16) | ($rgb[1] << 8) | $rgb[2])
                : 0xF4B400;
            $elementData[] = [
                'id' => $star->id,
                'name' => $star->name,
                'circle_color' => $circleColor,
            ];
        }

        // Template della riga: container + cerchio colorato + nome della stella
        $templateContainer = new Rectangle('sl_template_container');
        $templateContainer->setColor(0xE8EEF4);
        $templateContainer->setBorderColor(0x999999);
        $templateContainer->setBorderRadius(6);
        $templateContainer->addAttributes('use_cell_tooltip', false);

        $templateCircle = new Circle('sl_template_circle');
        $templateCircle->setOrigin(26, 25); // Cerchio centrato verticalmente nella riga
        $templateCircle->setRadius(15);
        $templateCircle->setColor(0xF4B400);
        $templateCircle->addAttributes('use_cell_tooltip', false);

        $templateText = new Text('sl_template_text');
        $templateText->setText('{label}');
        $templateText->setColor(0x000000);
        $templateText->setFontSize(16);
        $templateText->setFontFamily(Helper::DEFAULT_FONT_FAMILY);
        $templateText->addAttributes('text_offset_x', 40); // Nome subito dopo il cerchio (bordo a cellX+41)
        $templateText->addAttributes('text_center_y', true); // Centrato verticalmente nella riga
        $templateText->addAttributes('use_cell_tooltip', false);

        $templateGrid = new TemplateGridDraw('sl_stars_template');
        $templateGrid->addTemplate($templateContainer);
        $templateGrid->addTemplate($templateCircle);
        $templateGrid->addTemplate($templateText);
        $templateGrid->addTemplateWithMapping('{label}', 'name');

        // Griglia a sinistra nella modal: ogni stella una riga compatta
        $grid = new GridDraw('sl_stars_grid');
        $grid->setOrigin(0, 0);
        $grid->setSize(380, 520);
        $grid->setElementsPerRow(1);
        $grid->setElementHeight(50); // Riga singola: cerchio + nome sulla stessa linea
        $grid->setElementSpacing(6);
        $grid->setBaseZIndex(20030);
        $grid->setElementData($elementData);
        $grid->setTemplateGrid($templateGrid);
        $grid->setOnClickJs('clickLocationStar');
        $grid->build();

        $items = [];
        foreach ($grid->getDrawItems() as $item) {
            $items[] = $item->buildJson();
        }

        // Handler click riga (file dedicato): per ora solo console.log di id e nome
        $clickJs = file_get_contents(resource_path('js/function/modal/click_location_star.blade.php'));

        return response()->json([
            'success' => true,
            'items' => $items,
            'scroll_init_js' => $grid->getScrollInitJs() . "\n" . $clickJs,
        ]);
    }

    /**
     * Dettaglio stella per la SelectLocationDraw: TabDraw (Pianeta attiva,
     * Region, Luogo) nello spazio restante della modal + sistema stellare
     * animato nella prima tab.
     */
    public function starDetail(Request $request): \Illuminate\Http\JsonResponse
    {
        $starId = (int) $request->input('star_id');
        $star = Star::with('zones.zonePlanets.planet')->find($starId);
        if ($star === null) {
            return response()->json([
                'success' => false,
                'message' => 'Stella non trovata',
            ], 404);
        }

        // TabDraw a destra della griglia stelle (griglia larga 420px)
        $tabDraw = new TabDraw('sl_detail_tabs');
        $tabDraw->setOrigin(390, 10);
        $tabDraw->setSize(830, 590);
        // baseZIndex-40 = z del pannello: deve essere > 20005 (viewport modal)
        $tabDraw->setBaseZIndex(20060);

        // Sistema stellare: pannello figlio della tab "Pianeta"
        // (altezza ridotta: sotto c'e' spazio per il container info pianeta)
        $sys = new StarSystemDraw('sl_detail_sys');
        $sys->setSize(830, 420);
        $sys->setSelectedPlanetId((int) $request->input('planet_id', 0));
        $panel = $sys->build($star);

        $tabDraw->addTab('Pianeta', 'pianeta', [$panel]);
        $tabDraw->addTab('Regione', 'region', []);
        $tabDraw->addTab('Luogo', 'luogo', []);
        $tabDraw->setPrimaryTab('pianeta'); // solo la prima attiva
        $tabDraw->disableTab('region');     // bloccate: non cliccabili
        $tabDraw->disableTab('luogo');
        $tabDraw->build();

        // La tab Pianeta e' pre-selezionata: mostra i suoi bordi attivi
        foreach ($tabDraw->getDrawItems() as $item) {
            $uid = $item->getUid();
            if (strpos($uid, '_tab_border_') !== false && substr($uid, -7) === 'pianeta') {
                $item->setRenderable(true);
            }
        }

        $items = [];
        foreach ($tabDraw->getDrawItems() as $item) {
            $items[] = $item->buildJson();
        }
        foreach ($sys->getDrawItems() as $item) {
            $items[] = $item->buildJson();
        }

        // JS animazione orbite dei pianeti
        $center = $sys->getCenter();
        $config = [
            'cx' => $center['x'],
            'cy' => $center['y'],
            'panelUid' => $sys->getUid() . '_panel',
            'orbits' => $sys->getOrbitRadii(),
            'planets' => $sys->getPlanetConfigs(),
        ];
        $animJs = file_get_contents(resource_path('js/function/modal/star_system_anim.blade.php'));
        // Handler click pianeta (container info sotto il sistema)
        $animJs .= "\n" . file_get_contents(resource_path('js/function/modal/click_planet_detail.blade.php'));
        $animJs .= "\nwindow.startStarSystemAnimation(" . json_encode($config) . ");";

        return response()->json([
            'success' => true,
            'items' => $items,
            'init_js' => $animJs,
        ]);
    }

    /**
     * Dettaglio pianeta: container sotto il sistema stellare con cerchio
     * colorato a sinistra e nome + informazioni a destra.
     */
    public function planetDetail(Request $request): \Illuminate\Http\JsonResponse
    {
        $planetId = (int) $request->input('planet_id');
        $planet = Planet::with('climate', 'zonePlanets.zone')->find($planetId);
        if ($planet === null) {
            return response()->json([
                'success' => false,
                'message' => 'Pianeta non trovato',
            ], 404);
        }

        $items = [];
        $zBase = 20070;

        // Container info (sotto il sistema stellare, dentro la tab Pianeta)
        $box = new Rectangle('pl_detail_box');
        $box->setOrigin(390, 478);
        $box->setSize(830, 118);
        $box->setColor(0xFFFFFF);
        $box->setBorderColor(0xCCCCCC);
        $box->setThickness(1);
        $box->setBorderRadius(8);
        $box->addAttributes('z_index', $zBase);
        $items[] = $box->buildJson();

        // Cerchio pianeta colorato (sinistra): rgb del pianeta o palette
        $palette = [0x58A6FF, 0xFF8A65, 0xBA68C8, 0x4DD0E1, 0xFFD54F, 0xA1887F, 0x81C784];
        $planetColor = $palette[$planetId % count($palette)];
        if (!empty($planet->rgb)) {
            $rgbParts = array_map('intval', explode(',', (string) $planet->rgb));
            if (count($rgbParts) === 3) {
                $planetColor = ($rgbParts[0] << 16) | ($rgbParts[1] << 8) | $rgbParts[2];
            }
        }
        $planetCircle = new Circle('pl_detail_planet');
        $planetCircle->setOrigin(472, 537);
        $planetCircle->setRadius(24);
        $planetCircle->setColor($planetColor);
        $planetCircle->addAttributes('z_index', $zBase + 1);
        $items[] = $planetCircle->buildJson();

        // Nome + informazioni (destra)
        $zone = $planet->zonePlanets->first()?->zone;
        $zoneName = $zone?->name ?? '—';
        $isHabitable = (bool) ($zone?->habitable ?? false);
        $habitableLabel = $isHabitable ? 'Sì' : 'No';
        $climateName = $planet->climate?->name ?? '—';
        $region = ($planet->planet_region_width ?? '?') . 'x' . ($planet->planet_region_height ?? '?');
        $description = \Illuminate\Support\Str::limit((string) ($planet->description ?? ''), 90);

        $lines = [
            ['text' => (string) $planet->name, 'y' => 502, 'size' => 15, 'color' => 0x111827],
            ['text' => 'Zona: ' . $zoneName, 'y' => 524, 'size' => 11, 'color' => 0x444444],
            ['text' => 'Clima: ' . $climateName, 'y' => 542, 'size' => 11, 'color' => 0x444444],
            ['text' => 'Regione: ' . $region, 'y' => 558, 'size' => 11, 'color' => 0x444444],
            ['text' => 'Abitabile: ' . $habitableLabel, 'y' => 576, 'size' => 11, 'color' => 0x444444],
            ['text' => $description, 'y' => 592, 'size' => 10, 'color' => 0x777777],
        ];

        foreach ($lines as $i => $line) {
            $text = new Text('pl_detail_text_' . $i);
            $text->setOrigin(520, $line['y']);
            $text->setText($line['text']);
            $text->setColor($line['color']);
            $text->setFontSize($line['size']);
            $text->setFontFamily(\App\Helper\Helper::DEFAULT_FONT_FAMILY);
            $text->addAttributes('z_index', $zBase + 2 + $i);
            $items[] = $text->buildJson();
        }

        // Pulsante "Seleziona pianeta" solo se la zona e' abitabile
        if ($isHabitable) {
            $btn = new ButtonDraw('pl_detail_select');
            $btn->setOrigin(1030, 558);
            $btn->setSize(175, 36);
            $btn->setString('Seleziona pianeta');
            $btn->setColorButton(0x2563EB);
            $btn->setColorString(0xFFFFFF);
            $btn->setTextFontSize(13);
            $btn->setOnClick("window['selectPlanet'](" . $planetId . ");");
            $btn->build();
            foreach ($btn->getDrawItems() as $btnItem) {
                $btnItem->addAttributes('z_index', $zBase + 10);
                $items[] = $btnItem->buildJson();
            }
        }

        return response()->json([
            'success' => true,
            'items' => $items,
            'habitable' => $isHabitable,
            'planet_id' => $planetId,
            'init_js' => file_get_contents(resource_path('js/function/modal/select_planet.blade.php')),
        ]);
    }

    /**
     * Contenuto tab Luogo dopo la selezione pianeta (placeholder: testo).
     */
    public function planetSelect(Request $request): \Illuminate\Http\JsonResponse
    {
        $planetId = (int) $request->input('planet_id');
        $planet = Planet::with('climate', 'zonePlanets.zone')->find($planetId);
        if ($planet === null) {
            return response()->json([
                'success' => false,
                'message' => 'Pianeta non trovato',
            ], 404);
        }

        $items = [];
        $zBase = 20080;

        // Card "cosa hai selezionato" (stesso stile della card pianeta)
        $box = new Rectangle('pl_sel_box');
        $box->setOrigin(400, 60);
        $box->setSize(800, 130);
        $box->setColor(0xFFFFFF);
        $box->setBorderColor(0xCCCCCC);
        $box->setThickness(1);
        $box->setBorderRadius(8);
        $box->addAttributes('z_index', $zBase);
        $box->addAttributes('tab_uid', 'region');
        $items[] = $box->buildJson();

        // Cerchio pianeta colorato (sinistra)
        $planetColor = 0x888888;
        if (!empty($planet->rgb)) {
            $rgbParts = array_map('intval', explode(',', (string) $planet->rgb));
            if (count($rgbParts) === 3) {
                $planetColor = ($rgbParts[0] << 16) | ($rgbParts[1] << 8) | $rgbParts[2];
            }
        }
        $planetCircle = new Circle('pl_sel_planet');
        $planetCircle->setOrigin(485, 125);
        $planetCircle->setRadius(22);
        $planetCircle->setColor($planetColor);
        $planetCircle->addAttributes('z_index', $zBase + 1);
        $planetCircle->addAttributes('tab_uid', 'region');
        $items[] = $planetCircle->buildJson();

        // Testi (destra)
        $zone = $planet->zonePlanets->first()?->zone;
        $climate = $planet->climate?->name ?? '—';
        $habitableLabel = $zone?->habitable ? 'Sì' : 'No';

        $lines = [
            ['text' => 'Pianeta selezionato', 'y' => 88, 'size' => 10, 'color' => 0x777777],
            ['text' => (string) $planet->name, 'y' => 110, 'size' => 16, 'color' => 0x111827],
            ['text' => 'Zona: ' . ($zone?->name ?? '—'), 'y' => 132, 'size' => 11, 'color' => 0x444444],
            ['text' => 'Clima: ' . $climate . '  ·  Abitabile: ' . $habitableLabel, 'y' => 150, 'size' => 11, 'color' => 0x444444],
        ];

        foreach ($lines as $i => $line) {
            $text = new Text('pl_sel_text_' . $i);
            $text->setOrigin(525, $line['y']);
            $text->setText($line['text']);
            $text->setColor($line['color']);
            $text->setFontSize($line['size']);
            $text->setFontFamily(\App\Helper\Helper::DEFAULT_FONT_FAMILY);
            $text->addAttributes('z_index', $zBase + 2 + $i);
            $text->addAttributes('tab_uid', 'region');
            $items[] = $text->buildJson();
        }

        // Pulsante rosso "Torna indietro" (se la stella e' nota)
        $starId = (int) ($zone?->star_id ?? 0);
        if ($starId > 0) {
            $back = new ButtonDraw('pl_sel_back');
            $back->setOrigin(1010, 152);
            $back->setSize(175, 36);
            $back->setString('Torna indietro');
            $back->setColorButton(0xDC2626);
            $back->setColorString(0xFFFFFF);
            $back->setTextFontSize(13);
            $back->setOnClick("window['goBackPlanet'](" . $starId . ", " . $planetId . ");");
            $back->build();
            foreach ($back->getDrawItems() as $btnItem) {
                $btnItem->addAttributes('z_index', $zBase + 10);
                $btnItem->addAttributes('tab_uid', 'region');
                $items[] = $btnItem->buildJson();
            }
        }

        // Viewport scrollabile (drag&drop) sotto la card: mappa unica del
        // pianeta con linee di griglia tra le regioni
        $mapFile = $planet->id . '.png';
        $hasMap = Storage::disk('planet_maps')->exists($mapFile);

        $viewport = new ScrollViewportDraw('pl_map_viewport');
        $viewport->setOrigin(400, 200);
        $viewport->setSize(800, 280);
        $viewport->setColor(0xFFFFFF);
        $viewport->setBorderColor(0xCBD5E1);
        $viewport->setBorderWidth(1);
        $viewport->setBorderRadius(8);
        $viewport->setBaseZIndex($zBase + 20);

        $gridW = max(1, (int) ($planet->planet_region_width ?? 1));
        $gridH = max(1, (int) ($planet->planet_region_height ?? 1));
        $viewport->setExtraAttribute('region_grid_w', $gridW);
        $viewport->setExtraAttribute('region_grid_h', $gridH);

        if ($hasMap) {
            // Immagine mappa: dimensione reale ma limitata a 4096px sul lato
            // maggiore (le texture GPU hanno un limite massimo, oltre -> nera)
            $mapPath = Storage::disk('planet_maps')->path($mapFile);
            $size = @getimagesize($mapPath);
            $realW = $size ? (int) $size[0] : 800;
            $realH = $size ? (int) $size[1] : 800;
            $scale = min(1.0, 4096 / max($realW, $realH));
            $imgW = (int) round($realW * $scale);
            $imgH = (int) round($realH * $scale);
            $imgX = 400;
            $imgY = 200;

            $mapImg = new Image('pl_map_img');
            $mapImg->setSrc(Storage::disk('planet_maps')->url($mapFile));
            $mapImg->setOrigin($imgX, $imgY);
            $mapImg->setSize($imgW, $imgH);
            $viewport->addChild($mapImg);

            // Linee di griglia bianche tra le regioni (sopra l'immagine)
            $lineColor = 0xFFFFFF;
            for ($i = 1; $i < $gridW; $i++) {
                $line = new Rectangle('pl_map_vline_' . $i);
                $line->setOrigin($imgX + (int) round($imgW * $i / $gridW), $imgY);
                $line->setSize(2, $imgH);
                $line->setColor($lineColor);
                $viewport->addChild($line);
            }
            for ($j = 1; $j < $gridH; $j++) {
                $line = new Rectangle('pl_map_hline_' . $j);
                $line->setOrigin($imgX, $imgY + (int) round($imgH * $j / $gridH));
                $line->setSize($imgW, 2);
                $line->setColor($lineColor);
                $viewport->addChild($line);
            }
        } else {
            $placeholder = new Text('pl_map_placeholder');
            $placeholder->setCenterAnchor(true);
            $placeholder->setOrigin(800, 400);
            $placeholder->setText('Mappa del pianeta non ancora generata');
            $placeholder->setColor(0x64748B);
            $placeholder->setFontSize(14);
            $placeholder->setFontFamily(\App\Helper\Helper::DEFAULT_FONT_FAMILY);
            $viewport->addChild($placeholder);
        }

        $viewport->build();
        foreach ($viewport->getDrawItems() as $vItem) {
            $vItem->addAttributes('tab_uid', 'region');
            $items[] = $vItem->buildJson();
        }

        // JS click regione: borda + card sotto il viewport
        $regionsData = $planet->regions()->get(['id', 'pos_x', 'pos_y', 'name', 'state'])
            ->map(fn($r) => ['id' => $r->id, 'x' => (int) $r->pos_x, 'y' => (int) $r->pos_y, 'name' => $r->name, 'state' => $r->state])
            ->values()
            ->all();
        $clickJs = file_get_contents(resource_path('js/function/modal/planet_map_region_click.blade.php'));
        $clickJs = str_replace('__REGIONS_JSON__', json_encode($regionsData), $clickJs);
        $planetData = [
            'id' => $planet->id,
            'name' => $planet->name,
            'description' => $planet->description,
        ];
        $clickJs = str_replace('__PLANET_JSON__', json_encode($planetData), $clickJs);

        return response()->json([
            'success' => true,
            'items' => $items,
            'init_js' => $clickJs,
        ]);
    }

    // Terza tab (luogo): card di conferma con info pianeta + regione selezionata.
    // Stessa posizione/stile della card pianeta (pl_sel_*).
    public function regionConfirm(Request $request)
    {
        $planet = Planet::query()->findOrFail($request->input('planet_id'));
        $rx = (int) $request->input('region_x');
        $ry = (int) $request->input('region_y');
        $region = $planet->regions()->where('pos_x', $rx)->where('pos_y', $ry)->first();

        $items = [];
        $zBase = 20070;

        // Card (stessa posizione della card pianeta: 400,60 800x130)
        $box = new Rectangle('pl_conf_box');
        $box->setOrigin(400, 60);
        $box->setSize(800, 130);
        $box->setColor(0xFFFFFF);
        $box->setBorderColor(0xCCCCCC);
        $box->setThickness(1);
        $box->setBorderRadius(8);
        $box->addAttributes('z_index', $zBase);
        $box->addAttributes('tab_uid', 'luogo');
        $items[] = $box->buildJson();

        // Cerchio pianeta colorato (sinistra)
        $planetColor = 0x888888;
        if (!empty($planet->rgb)) {
            $rgbParts = array_map('intval', explode(',', (string) $planet->rgb));
            if (count($rgbParts) === 3) {
                $planetColor = ($rgbParts[0] << 16) | ($rgbParts[1] << 8) | $rgbParts[2];
            }
        }
        $planetCircle = new Circle('pl_conf_planet');
        $planetCircle->setOrigin(485, 125);
        $planetCircle->setRadius(22);
        $planetCircle->setColor($planetColor);
        $planetCircle->addAttributes('z_index', $zBase + 1);
        $planetCircle->addAttributes('tab_uid', 'luogo');
        $items[] = $planetCircle->buildJson();

        // Testi (destra)
        $regName = $region?->name ?? ('Regione ' . $rx . ',' . $ry);
        $lines = [
            ['text' => 'Conferma selezione', 'y' => 88, 'size' => 10, 'color' => 0x777777],
            ['text' => (string) $planet->name, 'y' => 110, 'size' => 16, 'color' => 0x111827],
            ['text' => 'Regione: ' . $regName . '  (' . $rx . ', ' . $ry . ')', 'y' => 132, 'size' => 11, 'color' => 0x444444],
            ['text' => 'ID pianeta: ' . $planet->id . '   ID regione: ' . ($region?->id ?? '-'), 'y' => 150, 'size' => 10, 'color' => 0x94A3B8],
        ];

        foreach ($lines as $i => $line) {
            $text = new Text('pl_conf_text_' . $i);
            $text->setOrigin(525, $line['y']);
            $text->setText($line['text']);
            $text->setColor($line['color']);
            $text->setFontSize($line['size']);
            $text->setFontFamily(\App\Helper\Helper::DEFAULT_FONT_FAMILY);
            $text->addAttributes('z_index', $zBase + 2 + $i);
            $text->addAttributes('tab_uid', 'luogo');
            $items[] = $text->buildJson();
        }

        // Pulsante rosso "Torna indietro" -> tab Region con selezione attiva
        $back = new ButtonDraw('pl_conf_back');
        $back->setOrigin(1010, 152);
        $back->setSize(175, 36);
        $back->setString('Torna indietro');
        $back->setColorButton(0xDC2626);
        $back->setColorString(0xFFFFFF);
        $back->setTextFontSize(13);
        $back->setOnClick("window['__planetMapBackToRegion']();");
        $back->build();
        foreach ($back->getDrawItems() as $btnItem) {
            $btnItem->addAttributes('z_index', $zBase + 10);
            $btnItem->addAttributes('tab_uid', 'luogo');
            $items[] = $btnItem->buildJson();
        }

        // La griglia tile = dimensioni canvas immagine (region->width/height tile da 40px)
        $tilesData = [];
        $tileW = max(1, (int) ($region?->width ?? 1));
        $tileH = max(1, (int) ($region?->height ?? 1));
        if ($region && $region->filename) {
            $jsonContent = Storage::disk('regions')->get($region->id . '/' . $region->filename);
            $map = json_decode($jsonContent, true);
            $entries = Region::normalizeMap($map);
            $tileIds = array_values(array_unique(array_filter(array_map(fn($e) => $e['tile_id'] ?? null, $entries))));
            $tiles = Tile::whereIn('id', $tileIds)->get()->keyBy('id');
            foreach ($entries as $e) {
                $tid = $e['tile_id'] ?? null;
                if (!$tid) continue;
                $t = $tiles->get($tid);
                $tileImg = Storage::disk('public')->exists('tiles/' . $tid . '.png')
                    ? '/storage/tiles/' . $tid . '.png'
                    : null;
                $tilesData[] = [
                    'i' => $e['i'],
                    'j' => $e['j'],
                    'tile_id' => $tid,
                    'name' => $t?->name,
                    'color' => $t?->color,
                    'image' => $tileImg,
                    'liquid' => ((int) ($t?->type ?? 0) === 1),
                ];
            }
        }

        // Viewport scrollabile con immagine regione + griglia bianca (tile cliccabili)
        $tileViewport = new ScrollViewportDraw('pl_tile_viewport');
        $tileViewport->setOrigin(400, 210);
        $tileViewport->setSize(800, 280);
        $tileViewport->setColor(0xFFFFFF);
        $tileViewport->setBorderColor(0xCBD5E1);
        $tileViewport->setBorderWidth(1);
        $tileViewport->setBorderRadius(8);
        $tileViewport->setBaseZIndex($zBase + 20);

        $tileViewport->setExtraAttribute('tile_grid_w', $tileW);
        $tileViewport->setExtraAttribute('tile_grid_h', $tileH);

        $regionImg = $region?->modified_image ?: ($region?->original_image ?? null);
        $hasRegionImg = $region && $regionImg && Storage::disk('map_tile')->exists($region->id . '/' . $regionImg);

        if ($hasRegionImg) {
            $imgPath = Storage::disk('map_tile')->path($region->id . '/' . $regionImg);
            $size = @getimagesize($imgPath);
            $realW = $size ? (int) $size[0] : 800;
            $realH = $size ? (int) $size[1] : 800;
            $scale = min(1.0, 4096 / max($realW, $realH));
            $imgW = (int) round($realW * $scale);
            $imgH = (int) round($realH * $scale);
            $imgX = 400;
            $imgY = 210;

            $mapImg = new Image('pl_tile_img');
            $mapImg->setSrc(Storage::disk('map_tile')->url($region->id . '/' . $regionImg));
            $mapImg->setOrigin($imgX, $imgY);
            $mapImg->setSize($imgW, $imgH);
            $tileViewport->addChild($mapImg);

            // Griglia bianca tra i tile (sopra l'immagine)
            for ($i = 1; $i < $tileW; $i++) {
                $line = new Rectangle('pl_tile_vline_' . $i);
                $line->setOrigin($imgX + (int) round($imgW * $i / $tileW), $imgY);
                $line->setSize(2, $imgH);
                $line->setColor(0xFFFFFF);
                $tileViewport->addChild($line);
            }
            for ($j = 1; $j < $tileH; $j++) {
                $line = new Rectangle('pl_tile_hline_' . $j);
                $line->setOrigin($imgX, $imgY + (int) round($imgH * $j / $tileH));
                $line->setSize($imgW, 2);
                $line->setColor(0xFFFFFF);
                $tileViewport->addChild($line);
            }
        } else {
            $placeholder = new Text('pl_tile_placeholder');
            $placeholder->setCenterAnchor(true);
            $placeholder->setOrigin(800, 400);
            $placeholder->setText('Mappa regione non ancora generata');
            $placeholder->setColor(0x64748B);
            $placeholder->setFontSize(14);
            $placeholder->setFontFamily(\App\Helper\Helper::DEFAULT_FONT_FAMILY);
            $tileViewport->addChild($placeholder);
        }

        $tileViewport->build();
        foreach ($tileViewport->getDrawItems() as $vItem) {
            $vItem->addAttributes('tab_uid', 'luogo');
            $items[] = $vItem->buildJson();
        }

        $starId = (int) ($planet->zonePlanets->first()?->zone?->star_id ?? 0);
        $regionData = ['id' => $region?->id, 'name' => $region?->name, 'w' => $tileW, 'h' => $tileH];
        $planetData = ['id' => $planet->id, 'name' => $planet->name];

        $tileClickJs = file_get_contents(resource_path('js/function/modal/region_tile_click.blade.php'));
        $tileClickJs .= "\n" . file_get_contents(resource_path('js/function/modal/region_tile_confirm.blade.php'));
        $tileClickJs = str_replace('__TILES_JSON__', json_encode($tilesData), $tileClickJs);
        $tileClickJs = str_replace('__REGION_JSON__', json_encode($regionData), $tileClickJs);
        $tileClickJs = str_replace('__PLANET_JSON__', json_encode($planetData), $tileClickJs);
        $tileClickJs = str_replace('__STAR_ID__', (string) $starId, $tileClickJs);

        return response()->json([
            'success' => true,
            'items' => $items,
            'init_js' => $tileClickJs,
        ]);
    }

    public function close(Request $request)
    {
        ini_set('memory_limit', '-1');
        $player_id = $request->input('player_id');

        \Log::info("Player connection closed", [
            'player_id' => $player_id,
            'timestamp' => now(),
            'ip' => $request->ip()
        ]);

        $player = Player::find($player_id);
        if ($player) {
            $sessionId = $player->actual_session_id;
            $elementHasPositionIds = ElementHasPosition::query()
                ->where('player_id', $player_id)
                ->where('session_id', $sessionId)
                ->pluck('id')
                ->toArray();

            // Stop element containers and set elements to death
            if (!empty($elementHasPositionIds)) {
                try {
                    app(DockerContainerService::class)->stopElementHasPositionContainers($elementHasPositionIds);
                    ElementHasPosition::whereIn('id', $elementHasPositionIds)->update(['state' => ElementHasPosition::STATE_DEATH]);
                } catch (\Throwable $e) {
                    \Log::error("Errore nello stop dei container element su close per player {$player_id}: " . $e->getMessage());
                }
            }

            //Stop Container
            StopPlayerContainersJob::dispatch($player);
            \Log::info("StopPlayerContainersJob dispatched for player {$player_id}");

        }

        return response()->json(['success' => true, 'message' => 'Connection closed successfully']);
    }

    public function clear(Request $request)
    {
        ini_set('memory_limit', '-1');
        $playerId = $request->input('player_id');
        $sessionId = $request->input('session_id');

        Log::info("Clearing screen for player", [
            'player_id' => $playerId,
            'session_id' => $sessionId,
            'timestamp' => now()
        ]);

        // Use the cache system
        ObjectCache::buffer($sessionId);
        $drawItems = [];

        // Clear all existing elements
        $existingObjects = ObjectCache::all($sessionId);
        foreach ($existingObjects as $uid => $object) {
            $objectClear = new ObjectClear($uid, $sessionId);
            $drawItems[] = $objectClear->get();
        }
        ObjectCache::clear($sessionId);

        // Stop player containers
        $player = Player::find($playerId);
        if ($player) {
            StopPlayerContainersJob::dispatch($player);
            Log::info("StopPlayerContainersJob dispatched for player {$playerId} from clear()");
        }

        return response()->json(['success' => true, 'items' => $drawItems]);
    }

    public function setElementInMap(Request $request)
    {
        ini_set('memory_limit', '-1');

        $birth_region_id = $request->birth_region_id;
        $birthRegion = BirthRegion::find($birth_region_id);
        $birthClimate = BirthClimate::find($birthRegion->birth_climate_id);

        $player = Player::query()->where('birth_region_id', $birthRegion->id)->first();
        if ($player === null) {
            return response()->json(['success' => false, 'message' => 'Player non trovato']);
        }

        $requestId = Str::uuid()->toString();
        $sessionId = $player->actual_session_id;

        // Buffer once outside the loop to accumulate all items
        ObjectCache::buffer($sessionId);
        $drawItems = [];

        $tiles = Tile::all();
        foreach ($tiles as $tile) {

            $percentage = 0;
            $elementHasTiles = ElementHasTile::query()
                ->where('tile_id', $tile->id)
                ->where('climate_id', $birthClimate->climate_id)
                ->get();

            foreach ($elementHasTiles as $elementHasTile) {

                if ($elementHasTile !== null) {
                    $percentage = $elementHasTile->percentage;
                }

                if ($percentage > 0) {
                    $spawn = Helper::chance($percentage);
                    if ($spawn) {

                        $coordinates = Helper::getTileCoordinates($birthRegion->id, $tile->id);
                        if (count($coordinates) > 0) {

                            $randomIndex = array_rand($coordinates);
                            $coordinate = $coordinates[$randomIndex];

                            $element = Element::find($elementHasTile->element_id);

                            $elementDraw = new ElementDraw($element, $coordinate['i'], $coordinate['j'], $player->id, $sessionId);
                            $elementDrawItems = $elementDraw->getDrawItems();
                            foreach ($elementDrawItems as $item) {
                                $objectDraw = new ObjectDraw($item, $sessionId);
                                $drawItems[] = $objectDraw->get();
                            }

                        }

                    }
                }

            }

        }

        // Flush and Send only once after the loop
        ObjectCache::flush($sessionId);

        if (count($drawItems) > 0) {
            DrawRequest::query()->create([
                'session_id' => $sessionId,
                'request_id' => $requestId,
                'player_id' => $player->id,
                'items' => json_encode($drawItems),
            ]);
        }

        return response()->json(['success' => true, 'message' => 'Birh Region ' . $birth_region_id]);

    }

    public function getTilesByBirthRegion(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $birthRegionId = (int) $request->input('birth_region_id');
        if ($birthRegionId <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'birth_region_id obbligatorio',
            ], 422);
        }

        $birthRegion = BirthRegion::query()
            ->with(['birthClimate'])
            ->find($birthRegionId);

        if ($birthRegion === null) {
            return response()->json([
                'success' => false,
                'message' => 'Birth region non trovata',
            ], 404);
        }

        $playerIds = Player::query()
            ->where('birth_region_id', $birthRegionId)
            ->pluck('id');

        $tiles = Helper::getBirthRegionTiles($birthRegion)->values()->toArray();
        $tileIndexByCoordinate = [];
        foreach ($tiles as $index => $tileData) {
            $tiles[$index]['entity'] = null;
            $tiles[$index]['element'] = null;
            $coordinateKey = $tileData['i'] . '_' . $tileData['j'];
            $tileIndexByCoordinate[$coordinateKey] = $index;
        }

        if ($playerIds->isNotEmpty()) {
            $entities = Entity::query()
                ->where('birth_region_id', $birthRegionId)
                ->whereNotNull('tile_i')
                ->whereNotNull('tile_j')
                ->where('state', Entity::STATE_LIFE)
                ->get();

            foreach ($entities as $entity) {
                $coordinateKey = $entity->tile_i . '_' . $entity->tile_j;
                if (!array_key_exists($coordinateKey, $tileIndexByCoordinate)) {
                    continue;
                }
                $tileIndex = $tileIndexByCoordinate[$coordinateKey];
                if ($tiles[$tileIndex]['entity'] === null) {
                    $tiles[$tileIndex]['entity'] = $entity->toArray();
                }
            }
        }

        if ($playerIds->isNotEmpty()) {

            $elementPositions = ElementHasPosition::query()
                ->where('birth_region_id', $birthRegionId)
                ->whereNotNull('tile_i')
                ->whereNotNull('tile_j')
                ->where('state', ElementHasPosition::STATE_LIFE)
                ->get();

            $elementIds = $elementPositions->pluck('element_id')->unique()->filter()->values();
            $elementsById = Element::query()
                ->whereIn('id', $elementIds)
                ->get()
                ->keyBy('id');

            foreach ($elementPositions as $elementPosition) {
                $coordinateKey = $elementPosition->tile_i . '_' . $elementPosition->tile_j;
                if (!array_key_exists($coordinateKey, $tileIndexByCoordinate)) {
                    continue;
                }

                $element = $elementsById->get($elementPosition->element_id);
                if ($element === null) {
                    continue;
                }

                $tileIndex = $tileIndexByCoordinate[$coordinateKey];
                if ($tiles[$tileIndex]['element'] !== null) {
                    continue;
                }

                $elementData = $element->toArray();
                $elementData['uid'] = $elementPosition->uid;
                $elementData['tile_i'] = $elementPosition->tile_i;
                $elementData['tile_j'] = $elementPosition->tile_j;
                $elementData['session_id'] = $elementPosition->session_id;
                $elementData['player_id'] = $elementPosition->player_id;
                $tiles[$tileIndex]['element'] = $elementData;
            }
        }

        return response()->json([
            'success' => true,
            'birth_region_id' => $birthRegionId,
            'tiles' => $tiles,
        ]);
    }

    public function getTileWalkable(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $birthRegionId = (int) $request->input('birth_region_id');
        if ($birthRegionId <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'birth_region_id obbligatorio',
            ], 422);
        }

        $birthRegion = BirthRegion::query()
            ->with(['birthClimate'])
            ->find($birthRegionId);

        if ($birthRegion === null) {
            return response()->json([
                'success' => false,
                'message' => 'Birth region non trovata',
            ], 404);
        }

        $tiles = Helper::getBirthRegionTiles($birthRegion)->values()->toArray();

        // Find map dimensions
        $maxI = 0;
        $maxJ = 0;
        foreach ($tiles as $tileData) {
            if ($tileData['i'] > $maxI) $maxI = $tileData['i'];
            if ($tileData['j'] > $maxJ) $maxJ = $tileData['j'];
        }

        // Create 2D array filled with 0 (not walkable by default)
        $tileWalkable = array_fill(0, $maxI + 1, array_fill(0, $maxJ + 1, 0));

        // Set walkable based on tile type: 1 = liquid (walkable), 0 = solid (not walkable)
        foreach ($tiles as $tileData) {
            $i = (int) $tileData['i'];
            $j = (int) $tileData['j'];
            $tileType = $tileData['tile']['type'] ?? null;
            // TYPE_LIQUID = 1 (walkable), TYPE_SOLID = 0 (not walkable)
            $tileWalkable[$i][$j] = ($tileType == FamilyTile::TYPE_LIQUID) ? 1 : 0;
        }

        return response()->json([
            'success' => true,
            'birth_region_id' => $birthRegionId,
            'tile_walkable' => $tileWalkable,
            'dimensions' => [
                'rows' => $maxI + 1,
                'cols' => $maxJ + 1,
            ],
        ]);
    }

    public function getTileCoordinates(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $birthRegionId = (int) $request->input('birth_region_id');
        if ($birthRegionId <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'birth_region_id obbligatorio',
            ], 422);
        }

        $birthRegion = BirthRegion::query()->find($birthRegionId);
        if ($birthRegion === null) {
            return response()->json([
                'success' => false,
                'message' => 'Birth region non trovata',
            ], 404);
        }

        // Le coordinate (pixel) di ogni tile sono salvate su BirthRegionDetail
        // (json_coordinates: center / top_left / top_right / bottom_left / bottom_right)
        $coordinatesByTile = [];
        $maxI = -1;
        $maxJ = -1;
        $details = BirthRegionDetail::query()
            ->where('birth_region_id', $birthRegionId)
            ->get();

        foreach ($details as $detail) {
            $i = (int) $detail->tile_i;
            $j = (int) $detail->tile_j;
            if ($i < 0 || $j < 0) {
                continue;
            }

            $coordinatesByTile[$i][$j] = $detail->json_coordinates;

            if ($i > $maxI) $maxI = $i;
            if ($j > $maxJ) $maxJ = $j;
        }

        // Stessa forma dell'array tile_walkable: matrice [i][j] dove ogni cella
        // contiene le coordinate del tile, oppure null se non disponibili
        $tileCoordinates = [];
        $count = 0;
        for ($i = 0; $i <= $maxI; $i++) {
            $row = [];
            for ($j = 0; $j <= $maxJ; $j++) {
                $coordinates = $coordinatesByTile[$i][$j] ?? null;
                if ($coordinates !== null) {
                    $count++;
                }
                $row[] = $coordinates;
            }
            $tileCoordinates[] = $row;
        }

        return response()->json([
            'success' => true,
            'birth_region_id' => $birthRegionId,
            'tile_coordinates' => $tileCoordinates,
            'count' => $count,
            'dimensions' => [
                'rows' => $maxI + 1,
                'cols' => $maxJ + 1,
            ],
        ]);
    }

    public function getBirthRegionDetails(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $birthRegionId = (int) $request->input('birth_region_id');
        if ($birthRegionId <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'birth_region_id obbligatorio',
            ], 422);
        }

        $details = BirthRegionDetail::query()
            ->where('birth_region_id', $birthRegionId)
            ->with(['birthRegionDetailData'])
            ->get();

        return response()->json([
            'success' => true,
            'birth_region_id' => $birthRegionId,
            'details' => $details,
        ]);
    }

    public function calculateChimicalElement(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $birthRegionId = (int) $request->input('birth_region_id');
        if ($birthRegionId <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'birth_region_id obbligatorio',
            ], 422);
        }

        $birthRegion = $this->findBirthRegionOrError($birthRegionId);
        if ($birthRegion instanceof \Illuminate\Http\JsonResponse) {
            return $birthRegion;
        }

        $player = Player::query()->where('birth_region_id', $birthRegion->id)->first();
        if ($player === null) {
            return response()->json(['success' => false, 'message' => 'Player non trovato']);
        }

        $playerId = $player->id;
        if (PlayerValue::hasAnyActive($playerId, [PlayerValue::KEY_CHIMICAL_ELEMENT])) {
            return response()->json([
                'success' => false,
                'message' => 'Job già in esecuzione',
            ], 409);
        }

        CalculateChimicalElementJob::dispatch($birthRegionId);

        return response()->json([
            'success' => true,
            'birth_region_id' => $birthRegionId,
            'message' => 'Job avviato',
        ]);
    }

    public function consumeChimicalElement(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $birthRegionId = (int) $request->input('birth_region_id');

        ConsumeChimicalElementJob::dispatch($birthRegionId);

        return response()->json([
            'success' => true,
            'birth_region_id' => $birthRegionId,
            'message' => 'Job avviato',
        ]);
    }

    public function calculateScore(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $playerId = (int) $request->input('player_id');
        
        if ($playerId <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'player_id obbligatorio',
            ], 422);
        }

        $player = Player::find($playerId);
        if ($player === null) {
            return response()->json([
                'success' => false,
                'message' => 'Player non trovato',
            ], 404);
        }

        // Recupera tutti gli score del player direttamente da PlayerHasScore
        $allPlayerScores = PlayerHasScore::query()
            ->where('player_id', $playerId)
            ->with('score')
            ->get()
            ->map(function ($playerHasScore) {
                return [
                    'score_id' => $playerHasScore->score_id,
                    'name' => $playerHasScore->score->name ?? 'Unknown',
                    'value' => $playerHasScore->value,
                ];
            });

        return response()->json([
            'success' => true,
            'player_id' => $playerId,
            'message' => 'Punteggi calcolati con successo',
            'scores' => $allPlayerScores,
        ]);
    }

    private function openMapWebSocket(string $host, int $targetPort)
    {
        $gatewayPort = (int) config('remote_docker.websocket_gateway_port', 9001);
        $socket = @stream_socket_client(
            "tcp://{$host}:{$gatewayPort}",
            $errno,
            $errstr,
            5
        );
        if ($socket === false) {
            throw new \RuntimeException("Connessione websocket al gateway fallita ({$errno}): {$errstr}");
        }
        stream_set_timeout($socket, 5);
        $this->performWebSocketHandshake($socket, $host, $gatewayPort, $targetPort);
        return $socket;
    }

    private function queryTileDetails($socket, int $tileI, int $tileJ): array
    {
        $payload = [
            'command' => 'get_birth_region_details',
            'params' => [
                'tile_i' => $tileI,
                'tile_j' => $tileJ,
            ],
        ];
        $this->writeWebSocketFrame($socket, json_encode($payload));
        $replyRaw = $this->readWebSocketFrame($socket);
        if ($replyRaw === null) {
            return ['success' => false];
        }
        $reply = json_decode($replyRaw, true);
        if (!is_array($reply)) {
            return ['success' => false];
        }
        return $reply;
    }

    private function performWebSocketHandshake($socket, string $host, int $gatewayPort, int $targetPort): void
    {
        $key = base64_encode(random_bytes(16));
        $headers = "GET /?port={$targetPort} HTTP/1.1\r\n";
        $headers .= "Host: {$host}:{$gatewayPort}\r\n";
        $headers .= "Upgrade: websocket\r\n";
        $headers .= "Connection: Upgrade\r\n";
        $headers .= "Sec-WebSocket-Key: {$key}\r\n";
        $headers .= "Sec-WebSocket-Version: 13\r\n\r\n";
        fwrite($socket, $headers);
        $response = '';
        while (!str_contains($response, "\r\n\r\n")) {
            $chunk = fread($socket, 1024);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $response .= $chunk;
        }
        if (!str_contains($response, ' 101 ')) {
            throw new \RuntimeException('Handshake websocket fallito: ' . trim($response));
        }
    }

    private function writeWebSocketFrame($socket, string $payload): void
    {
        $payloadLength = strlen($payload);
        $frame = chr(0x81);
        if ($payloadLength <= 125) {
            $frame .= chr(0x80 | $payloadLength);
        } elseif ($payloadLength <= 65535) {
            $frame .= chr(0x80 | 126) . pack('n', $payloadLength);
        } else {
            $frame .= chr(0x80 | 127) . pack('NN', 0, $payloadLength);
        }
        $mask = random_bytes(4);
        $frame .= $mask;
        $maskedPayload = '';
        for ($i = 0; $i < $payloadLength; $i++) {
            $maskedPayload .= $payload[$i] ^ $mask[$i % 4];
        }
        fwrite($socket, $frame . $maskedPayload);
    }

    private function readWebSocketFrame($socket): ?string
    {
        $header = $this->readExactBytes($socket, 2);
        if ($header === null) {
            return null;
        }
        $first = ord($header[0]);
        $second = ord($header[1]);
        $opcode = $first & 0x0f;
        $isMasked = ($second & 0x80) !== 0;
        $payloadLength = $second & 0x7f;
        if ($payloadLength === 126) {
            $extended = $this->readExactBytes($socket, 2);
            if ($extended === null) {
                return null;
            }
            $payloadLength = unpack('n', $extended)[1];
        } elseif ($payloadLength === 127) {
            $extended = $this->readExactBytes($socket, 8);
            if ($extended === null) {
                return null;
            }
            $parts = unpack('N2', $extended);
            $payloadLength = ($parts[1] << 32) + $parts[2];
        }
        $mask = '';
        if ($isMasked) {
            $mask = $this->readExactBytes($socket, 4) ?? '';
        }
        $payload = $payloadLength > 0 ? $this->readExactBytes($socket, (int) $payloadLength) : '';
        if ($payload === null) {
            return null;
        }
        if ($isMasked && $mask !== '') {
            $decoded = '';
            $len = strlen($payload);
            for ($i = 0; $i < $len; $i++) {
                $decoded .= $payload[$i] ^ $mask[$i % 4];
            }
            return $decoded;
        }
        return $payload;
    }

    private function readExactBytes($socket, int $length): ?string
    {
        $buffer = '';
        $remaining = $length;
        while ($remaining > 0) {
            $chunk = fread($socket, $remaining);
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $buffer .= $chunk;
            $remaining -= strlen($chunk);
        }
        return $buffer;
    }

    private function findBirthRegionOrError(int $birthRegionId): BirthRegion|\Illuminate\Http\JsonResponse
    {
        $birthRegion = BirthRegion::find($birthRegionId);
        if ($birthRegion === null) {
            return response()->json([
                'success' => false,
                'message' => 'Birth region non trovata',
            ], 404);
        }
        return $birthRegion;
    }

    private function getDetailsWithGenerators(int $birthRegionId)
    {
        return BirthRegionDetail::query()
            ->where('birth_region_id', $birthRegionId)
            ->whereNotNull('json_generator')
            ->get();
    }

    private function processGeneratorDetail(BirthRegionDetail $birthRegionDetail): ?array
    {
        $generatorData = is_string($birthRegionDetail->json_generator)
            ? json_decode($birthRegionDetail->json_generator, true)
            : $birthRegionDetail->json_generator;

        if (!is_array($generatorData) || !isset($generatorData['id'])) {
            return null;
        }

        $generator = GeneratorChimicalElement::with('chimicalElement')->find($generatorData['id']);
        if ($generator === null) {
            return null;
        }

        $chimicalElement = $generator->chimicalElement;

        $jsonChimicalElement = $chimicalElement ? json_encode([
            'id' => $chimicalElement->id,
            'name' => $chimicalElement->name,
            'symbol' => $chimicalElement->symbol,
        ]) : null;

        $data = [
            'json_chimical_element' => $jsonChimicalElement,
            'json_complex_chimical_element' => null,
            'quantity' => $generator->tick_quantity,
        ];

        $existing = BirthRegionDetailData::query()
            ->where('birth_region_detail_id', $birthRegionDetail->id)
            ->where('json_chimical_element', $jsonChimicalElement)
            ->first();

        if ($existing) {
            $data['quantity'] = $existing->quantity + $generator->tick_quantity;
            $existing->update($data);
        } else {
            BirthRegionDetailData::query()->create(array_merge($data, [
                'birth_region_detail_id' => $birthRegionDetail->id,
            ]));
        }

        return ['json_chimical_element' => $jsonChimicalElement, 'depth' => $generator->depth ?? 0];
    }

    private function distributeOverflowRecursive(
        BirthRegion $birthRegion,
        int $tileI,
        int $tileJ,
        int $excess,
        ?string $jsonChimicalElement,
        int $currentDepth,
        int $maxDepth
    ): array {
        $directions = [
            [-1, -1],
            [-1, 0],
            [-1, 1],
            [0, -1],
            [0, 1],
            [1, -1],
            [1, 0],
            [1, 1],
        ];

        $adjacents = [];
        foreach ($directions as [$di, $dj]) {
            $ni = $tileI + $di;
            $nj = $tileJ + $dj;

            if ($ni < 0 || $nj < 0 || $ni >= $birthRegion->height || $nj >= $birthRegion->width) {
                continue;
            }

            $adjacentDetail = BirthRegionDetail::query()
                ->where('birth_region_id', $birthRegion->id)
                ->where('tile_i', $ni)
                ->where('tile_j', $nj)
                ->first();

            if ($adjacentDetail) {
                $adjacents[] = $adjacentDetail;
            }
        }

        if (empty($adjacents) || $currentDepth >= $maxDepth) {
            return [];
        }

        $remaining = $excess;

        while ($remaining > 0) {
            $availableAdjacents = [];

            foreach ($adjacents as $adj) {
                $existingData = BirthRegionDetailData::query()
                    ->where('birth_region_detail_id', $adj->id)
                    ->where('json_chimical_element', $jsonChimicalElement)
                    ->first();

                if (!$existingData || $existingData->quantity < 100) {
                    $availableAdjacents[] = $adj;
                }
            }

            if (empty($availableAdjacents)) {
                break;
            }

            $target = $availableAdjacents[array_rand($availableAdjacents)];
            $portion = min($remaining, 100);

            $existingData = BirthRegionDetailData::query()
                ->where('birth_region_detail_id', $target->id)
                ->where('json_chimical_element', $jsonChimicalElement)
                ->first();

            if ($existingData) {
                $toAdd = min($portion, 100 - $existingData->quantity);
                $existingData->update([
                    'quantity' => $existingData->quantity + $toAdd,
                ]);
                $remaining -= $toAdd;
            } else {
                BirthRegionDetailData::query()->create([
                    'birth_region_detail_id' => $target->id,
                    'json_chimical_element' => $jsonChimicalElement,
                    'json_complex_chimical_element' => null,
                    'quantity' => $portion,
                ]);
                $remaining -= $portion;
            }
        }

        $nextDetailIds = [];
        if ($currentDepth + 1 < $maxDepth) {
            foreach ($adjacents as $adj) {
                $nextDetailIds[] = $adj->id;
            }
        }

        return $nextDetailIds;
    }

    /**
     * Ottiene la posizione attuale di un'entity
     */
    public function getPosition(Request $request): \Illuminate\Http\JsonResponse
    {
        $entityUid = $request->input('entity_uid');
        $elementUid = $request->input('element_uid');

        Log::info("getPosition: richiesta ricevuta", [
            'entity_uid' => $entityUid,
            'element_uid' => $elementUid,
            'all_input' => $request->all(),
            'content_type' => $request->header('Content-Type'),
            'method' => $request->method(),
        ]);

        if (!$entityUid && !$elementUid) {
            Log::warning("getPosition: nessun ID fornito", [
                'entity_uid' => $entityUid,
                'element_uid' => $elementUid,
            ]);
            return response()->json([
                'success' => false,
                'message' => 'entity_uid or element_uid is required',
            ], 400);
        }

        // Se è richiesto element_uid, restituisci la posizione dell'elemento
        if ($elementUid) {
            Log::info("getPosition: cercando elemento", ['element_uid' => $elementUid]);
            $elementPosition = ElementHasPosition::query()
                ->where('uid', $elementUid)
                ->where('state', ElementHasPosition::STATE_LIFE)
                ->first();

            if (!$elementPosition) {
                Log::warning("getPosition: elemento non trovato o morto", [
                    'element_uid' => $elementUid,
                    'state' => ElementHasPosition::STATE_LIFE,
                ]);
                return response()->json([
                    'success' => false,
                    'message' => 'Element not found or dead',
                ], 404);
            }

            Log::info("getPosition: posizione elemento trovata", [
                'element_uid' => $elementUid,
                'tile_i' => $elementPosition->tile_i,
                'tile_j' => $elementPosition->tile_j,
            ]);

            return response()->json([
                'success' => true,
                'element_uid' => $elementUid,
                'tile_i' => (int) $elementPosition->tile_i,
                'tile_j' => (int) $elementPosition->tile_j,
            ]);
        }

        // Altrimenti restituisci la posizione dell'entity (comportamento originale)
        Log::info("getPosition: cercando entity", ['entity_uid' => $entityUid]);
        $entity = Entity::query()->where('uid', $entityUid)->first();

        if (!$entity) {
            Log::warning("getPosition: entity non trovata", ['entity_uid' => $entityUid]);
            return response()->json([
                'success' => false,
                'message' => 'Entity not found',
            ], 404);
        }

        Log::info("getPosition: posizione entity trovata", [
            'entity_uid' => $entityUid,
            'tile_i' => $entity->tile_i,
            'tile_j' => $entity->tile_j,
        ]);

        return response()->json([
            'success' => true,
            'entity_uid' => $entityUid,
            'tile_i' => (int) $entity->tile_i,
            'tile_j' => (int) $entity->tile_j,
        ]);
    }

    /**
     * Aggiorna sul DB la posizione (tile_i, tile_j) di un'entity.
     *
     * Usata dal container entity: ad ogni step del movimento le variabili locali
     * i/j vengono aggiornate e questa API le persiste sul DB.
     */
    public function updateEntityPosition(Request $request): \Illuminate\Http\JsonResponse
    {
        $entityUid = $request->input('entity_uid');
        $tileI = $request->input('tile_i');
        $tileJ = $request->input('tile_j');

        if (!$entityUid || $tileI === null || $tileJ === null) {
            return response()->json([
                'success' => false,
                'message' => 'entity_uid, tile_i and tile_j are required',
            ], 400);
        }

        if (!is_numeric($tileI) || !is_numeric($tileJ)) {
            return response()->json([
                'success' => false,
                'message' => 'tile_i and tile_j must be numeric',
            ], 400);
        }

        $tileI = (int) $tileI;
        $tileJ = (int) $tileJ;

        if ($tileI < 0 || $tileJ < 0) {
            return response()->json([
                'success' => false,
                'message' => 'tile_i and tile_j must be positive',
            ], 400);
        }

        $entity = Entity::query()->where('uid', $entityUid)->first();

        if (!$entity) {
            return response()->json([
                'success' => false,
                'message' => 'Entity not found',
            ], 404);
        }

        $previousTileI = (int) $entity->tile_i;
        $previousTileJ = (int) $entity->tile_j;

        $entity->update(['tile_i' => $tileI, 'tile_j' => $tileJ]);

        Log::info("updateEntityPosition: entity {$entityUid} moved from ({$previousTileI}, {$previousTileJ}) to ({$tileI}, {$tileJ})");

        return response()->json([
            'success' => true,
            'entity_uid' => $entityUid,
            'tile_i' => $tileI,
            'tile_j' => $tileJ,
            'updated' => true,
        ]);
    }

    /**
     * Gestisce il movimento di un'entity
     */
    public function movement(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');

        $entityUid = $request->entity_uid;
        $entity = Entity::query()->where('uid', $entityUid)->with(['specie'])->first();

        $player_id = $entity->specie->player_id;
        PlayerValue::setFlag($player_id, PlayerValue::KEY_MOVEMENT, true);

        $currentTileI = $entity->tile_i;
        $currentTileJ = $entity->tile_j;
        $targetTileI = $entity->tile_i;
        $targetTileJ = $entity->tile_j;

        if ($request->has('action')) {
            $action = $request->action;
            if ($action === 'up') {
                $targetTileI--;
            } else if ($action === 'down') {
                $targetTileI++;
            } else if ($action === 'left') {
                $targetTileJ--;
            } else if ($action === 'right') {
                $targetTileJ++;
            }
        } else if ($request->has('target_i') && $request->has('target_j')) {
            $targetTileI = intval($request->target_i);
            $targetTileJ = intval($request->target_j);
        }

        //Get Tile
        $player = Player::find($player_id);
        $birthRegion = $player->birthRegion;
        $tiles = Helper::getBirthRegionTiles($birthRegion);
        $tilesByCoord = [];
        foreach ($tiles as $tileRow) {
            $tileI = (int) ($tileRow['i'] ?? $tileRow->i ?? 0);
            $tileJ = (int) ($tileRow['j'] ?? $tileRow->j ?? 0);
            $tileData = $tileRow['tile'] ?? $tileRow->tile ?? null;
            if ($tileData !== null) {
                $tilesByCoord[$tileI . ':' . $tileJ] = $tileData;
            }
        }

        //Check
        if ($targetTileI < 0 || $targetTileI >= $birthRegion->height || $targetTileJ < 0 || $targetTileJ >= $birthRegion->width) {
            return response()->json(['success' => true]);
        }

        $tile = $tilesByCoord[$targetTileI . ':' . $targetTileJ] ?? null;
        if (!is_array($tile) || ($tile['type'] ?? null) !== \App\Models\FamilyTile::TYPE_LIQUID) {
            return response()->json(['success' => true]);
        }

        //Get Path
        $mapSolidTiles = Helper::getMapSolidTiles($tiles, $birthRegion);

        $mapSolidTiles[$currentTileI][$currentTileJ] = 'A';
        $mapSolidTiles[$targetTileI][$targetTileJ] = 'B';
        $pathFinding = Helper::calculatePathFinding($mapSolidTiles);

        if ($pathFinding === null) {
            return response()->json(['success' => true]);
        }

        $updateCommands = [];
        $idsToClear = [];
        $drawCommands = [];
        ObjectCache::buffer($player->actual_session_id);

        $tileSize = Helper::TILE_SIZE;
        $mapStartX = Helper::MAP_START_X;
        $mapStartY = Helper::MAP_START_Y;
        $pathCount = count($pathFinding);

        foreach ($pathFinding as $key => $path) {

            $pathNodeI = $path[0];
            $pathNodeJ = $path[1];

            //Update position
            $entity->update(['tile_i' => $pathNodeI, 'tile_j' => $pathNodeJ]);

            $originX = ($tileSize * $pathNodeJ) + $mapStartX;
            $originY = ($tileSize * $pathNodeI) + $mapStartY;
            $xStart = $originX + ($tileSize / 2);
            $yStart = $originY + ($tileSize / 2);

            //Clear
            $circleName = 'circle_' . Str::random(20);
            $idsToClear[] = $circleName;

            $circle = new Circle($circleName);
            $circle->setOrigin($xStart, $yStart);
            $circle->setRadius($tileSize / 6);
            $circle->setColor('#FF0000');

            //Draw
            $drawCommands[] = $this->drawMapGroupObject($circle, $player->actual_session_id);

            if (($pathCount - 1) !== $key) {

                $nextPathNodeI = $pathFinding[$key + 1][0];
                $nextPathNodeJ = $pathFinding[$key + 1][1];

                $originX = ($tileSize * $nextPathNodeJ) + $mapStartX;
                $originY = ($tileSize * $nextPathNodeI) + $mapStartY;
                $xEnd = $originX + ($tileSize / 2);
                $yEnd = $originY + ($tileSize / 2);

                //Clear
                $multilineName = 'multiline_' . Str::random(20);
                $idsToClear[] = $multilineName;

                $linePath = new MultiLine($multilineName);
                $linePath->setPoint($xStart, $yStart);
                $linePath->setPoint($xEnd, $yEnd);
                $linePath->setColor('#FF0000');
                $linePath->setThickness(2);

                //Draw
                $drawCommands[] = $this->drawMapGroupObject($linePath, $player->actual_session_id);

                //Update Entity
                $updateObject = new ObjectUpdate($entityUid, $player->actual_session_id, 250);
                $updateObject->setAttributes('x', $xEnd);
                $updateObject->setAttributes('y', $yEnd);
                $updateObject->setAttributes('zIndex', 100);

                $updateData = $updateObject->get();
                foreach ($updateData as $data) {
                    $updateCommands[] = $data;
                }
                $updateCommands = array_merge(
                    $updateCommands,
                    $this->buildEntityCoordinatesTextUpdate($entityUid, $player->actual_session_id, (int) $nextPathNodeI, (int) $nextPathNodeJ, 250)
                );

            }

        }

        foreach ($updateCommands as $update)
            $drawCommands[] = $update;
        foreach ($idsToClear as $idToClear) {
            //Clear
            $clearObject = new ObjectClear($idToClear, $player->actual_session_id);
            $drawCommands[] = $clearObject->get();
        }
        $drawCommands[] = (new ObjectCode($this->buildPlayerValuesResetCode($player_id, PlayerValue::KEY_MOVEMENT), 1000))->get();
        ObjectCache::flush($player->actual_session_id);

        $request_id = Str::random(20);
        DrawRequest::query()->create([
            'session_id' => $player->actual_session_id,
            'request_id' => $request_id,
            'player_id' => $player_id,
            'items' => json_encode($drawCommands),
        ]);

        try {
            $entityContainer = Container::query()
                ->where('parent_type', Container::PARENT_TYPE_ENTITY)
                ->where('parent_id', $entity->id)
                ->first();

            if ($entityContainer) {
                $payload = [
                    'event' => 'movement',
                    'entity_uid' => $entityUid,
                    'current_tile_i' => $currentTileI,
                    'current_tile_j' => $currentTileJ,
                    'target_tile_i' => $targetTileI,
                    'target_tile_j' => $targetTileJ,
                ];
                app(DockerContainerService::class)->sendMessageToContainer($entityContainer, $payload);
            }
        } catch (\Throwable $e) {
            \Log::error("Errore notifica WS movimento entity {$entityUid}: " . $e->getMessage());
        }

        return response()->json(['success' => true]);
    }

    public function resetPlayerValues(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');

        Log::info('resetPlayerValues');

        $playerId = (int) $request->input('player_id');
        if ($playerId <= 0) {
            return response()->json(['success' => false, 'message' => 'player_id is required'], 422);
        }

        $resetAction = (string) $request->input('reset_action', '');
        if ($resetAction === PlayerValue::KEY_MOVEMENT) {
            PlayerValue::setFlag($playerId, PlayerValue::KEY_MOVEMENT, false);
        } elseif ($resetAction === PlayerValue::KEY_CONSUME) {
            PlayerValue::setFlag($playerId, PlayerValue::KEY_CONSUME, false);
        } elseif ($resetAction === PlayerValue::KEY_ATTACK) {
            PlayerValue::setFlag($playerId, PlayerValue::KEY_ATTACK, false);
        } elseif ($resetAction === PlayerValue::KEY_CHIMICAL_ELEMENT) {
            PlayerValue::setFlag($playerId, PlayerValue::KEY_CHIMICAL_ELEMENT, false);
        } else {
            // Backward compatibility: if no action is specified, reset all.
            PlayerValue::setFlag($playerId, PlayerValue::KEY_MOVEMENT, false);
            PlayerValue::setFlag($playerId, PlayerValue::KEY_CONSUME, false);
            PlayerValue::setFlag($playerId, PlayerValue::KEY_ATTACK, false);
            PlayerValue::setFlag($playerId, PlayerValue::KEY_CHIMICAL_ELEMENT, false);
        }

        return response()->json(['success' => true]);
    }

    public function getPlayerValues(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $playerId = (int) ($request->input('player_id') ?? $request->input('playerId'));
        if ($playerId <= 0) {
            return response()->json(['success' => false, 'message' => 'player_id is required'], 422);
        }

        $rows = PlayerValue::query()
            ->where('player_id', $playerId)
            ->get(['key', 'data_type', 'value']);

        $values = [];
        foreach ($rows as $row) {
            $values[$row->key] = PlayerValue::decodeValue($row->value, (string) $row->data_type);
        }

        return response()->json([
            'success' => true,
            'player_id' => $playerId,
            'values' => $values,
        ]);
    }

    public function checkModifier(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $playerId = (int) ($request->input('player_id') ?? $request->input('playerId'));
        $elementHasPositionId = (int) $request->input('element_has_position_id');

        $expiredPlayerDeleted = 0;
        $expiredElementDeleted = 0;

        if ($playerId > 0) {
            $expiredPlayerDeleted = PlayerModifier::query()
                ->where('player_id', $playerId)
                ->whereNotNull('finished_at')
                ->where('finished_at', '<', now())
                ->count();

            if ($expiredPlayerDeleted > 0) {
                Log::info('[checkModifier] Deleting ' . $expiredPlayerDeleted . ' expired modifiers for player ' . $playerId);
                $items = PlayerModifier::query()
                    ->where('player_id', $playerId)
                    ->whereNotNull('finished_at')
                    ->where('finished_at', '<', now())
                    ->get();
                foreach ($items as $item) {
                    $item->delete();
                }
            }

            // Cleanup all ElementModifiers for all elements belonging to this player
            $expiredElementDeleted = ElementModifier::query()
                ->whereHas('elementHasPosition', function ($query) use ($playerId) {
                    $query->where('player_id', $playerId);
                })
                ->whereNotNull('finished_at')
                ->where('finished_at', '<', now())
                ->count();

            if ($expiredElementDeleted > 0) {
                Log::info('[checkModifier] Deleting ' . $expiredElementDeleted . ' expired element modifiers for player ' . $playerId);
                $items = ElementModifier::query()
                    ->whereHas('elementHasPosition', function ($query) use ($playerId) {
                        $query->where('player_id', $playerId);
                    })
                    ->whereNotNull('finished_at')
                    ->where('finished_at', '<', now())
                    ->get();
                foreach ($items as $item) {
                    $item->delete();
                }
            }
        }

        return response()->json([
            'success' => true,
            'player_id' => $playerId,
            'element_has_position_id' => $elementHasPositionId,
            'expired_player_deleted' => $expiredPlayerDeleted,
            'expired_element_deleted' => $expiredElementDeleted,
        ]);
    }

    public function startObjective(Request $request, ObjectiveService $objectiveService): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $result = $objectiveService->startObjective($request);
        return response()->json($result['body'], $result['status']);
    }

    public function setObjectiveModalVisibility(Request $request, ObjectiveService $objectiveService): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $result = $objectiveService->setObjectiveModalVisibility($request);
        return response()->json($result['body'], $result['status']);
    }


    /**
     * Riceve la richiesta di divisione dal container entity (comando WS
     * 'division'). Per ora si limita a tracciare la chiamata con Log::info:
     * il workflow completo è preservato in divisionWorkflow() e potrà essere
     * riattivato sostituendo questo corpo con $this->divisionWorkflow($request).
     */
    public function division(Request $request)
    {
        $entityUid = (string) $request->input('entity_uid');

        Log::info("division: richiesta ricevuta per l'entity {$entityUid}");

        $entity = Entity::query()
            ->where('uid', $entityUid)
            ->where('state', Entity::STATE_LIFE)
            ->with(['specie'])
            ->first();

        if (!$entity || !$entity->specie) {
            return response()->json([
                'success' => false,
                'message' => 'Entity non trovata',
            ], 404);
        }

        $player = Player::query()->find($entity->specie->player_id);
        if (!$player || !$player->birthRegion) {
            return response()->json([
                'success' => false,
                'message' => 'Player o regione non trovati',
            ], 404);
        }

        // Controllo preliminare: la entity ha abbastanza punti vita per dividere
        $sufficientLifepoint = $this->entityHasEnoughLifepointToDivide($entity, $player);
        if (!$sufficientLifepoint) {
            return response()->json([
                'success' => false,
                'message' => 'Punti vita insufficienti per la divisione',
            ], 422);
        }

        // Cella adiacente libera intorno all'entity originale
        $spawnCell = $this->findFreeAdjacentCell($entity, $player);
        if ($spawnCell === null) {
            return response()->json([
                'success' => false,
                'message' => 'Nessuna cella adiacente libera disponibile',
            ], 422);
        }

        try {
            // Richiama il service con $division a true: crea il clone dell'entity
            // (tutte le tabelle) in una nuova posizione accanto all'originale.
            // Il container viene creato in Job separato (CreateEntityContainerJob).
            $entityCreationService = new EntityCreationService($player);
            $newEntity = $entityCreationService->createAllTablesForEntity(
                $spawnCell['i'],
                $spawnCell['j'],
                true,
                $entityUid
            );

            // Items di draw della nuova entity (EntityDraw): nessun DrawRequest,
            // vengono restituiti direttamente nella response
            $items = $this->buildEntityDrawItems($request, $player, $newEntity);
        } catch (\Throwable $e) {
            Log::error('Division failed', [
                'entity_uid' => $entityUid,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Errore durante la divisione',
            ], 500);
        }

        Log::info('Division completed', [
            'source_entity_uid' => $entityUid,
            'new_entity_uid' => $newEntity->uid,
            'new_entity_tile_i' => $newEntity->tile_i,
            'new_entity_tile_j' => $newEntity->tile_j,
        ]);

        return response()->json([
            'success' => true,
            'new_entity_uid' => $newEntity->uid,
            'items' => $items,
        ]);
    }

    /**
     * Verifica se l'entity ha abbastanza punti vita per dividere.
     *
     * Il controllo è:
     *  - il costo di divisione (PlayerValue::KEY_DIVISION_COST), e
     *  - i punti vita che verranno usati per la nuova entity
     *    (PlayerValue::KEY_LIFEPOINT_GENERATE_NEW_ENTITY)
     * devono essere coperti dal valore corrente del gene lifepoint della entity.
     */
    private function entityHasEnoughLifepointToDivide(Entity $entity, Player $player): bool
    {
        $lifepointGenome = Genome::query()
            ->where('entity_id', $entity->id)
            ->whereHas('gene', fn ($q) => $q->where('key', Gene::KEY_LIFEPOINT))
            ->first();

        if (!$lifepointGenome) {
            return false;
        }

        $lifepointInfo = EntityInformation::query()
            ->where('genome_id', $lifepointGenome->id)
            ->first();

        if (!$lifepointInfo) {
            return false;
        }

        $currentLife = (int) $lifepointInfo->value;
        $divisionCost = PlayerValue::getIntegerValue($player->id, PlayerValue::KEY_DIVISION_COST);

        return $currentLife >= $divisionCost;
    }

    private function findFreeAdjacentCell(Entity $entity, Player $player): ?array
    {
        $birthRegion = $player->birthRegion;
        $tiles = Helper::getBirthRegionTiles($birthRegion);
        $solidMap = Helper::getMapSolidTiles($tiles, $birthRegion);

        $directions = [
            [-1, 0],
            [1, 0],
            [0, -1],
            [0, 1],
        ];

        $candidates = [];
        foreach ($directions as [$di, $dj]) {
            $i = (int) $entity->tile_i + $di;
            $j = (int) $entity->tile_j + $dj;

            if ($i < 0 || $j < 0 || $i >= (int) $birthRegion->height || $j >= (int) $birthRegion->width) {
                continue;
            }

            if (($solidMap[$i][$j] ?? 'X') !== '0') {
                continue;
            }

            $occupied = Entity::query()
                ->where('state', Entity::STATE_LIFE)
                ->where('tile_i', $i)
                ->where('tile_j', $j)
                ->exists();
            if ($occupied) {
                continue;
            }

            $candidates[] = ['i' => $i, 'j' => $j];
        }

        if (empty($candidates)) {
            return null;
        }

        shuffle($candidates);
        return $candidates[0];
    }


    /**
     * API per attaccare un elemento: toglie punti vita e lo elimina se arriva a zero
     * Chiamata dal container entity durante l'attacco
     */
    public function attackElement(Request $request)
    {
        $entityUid = (string) $request->input('entity_uid');
        $elementUid = (string) $request->input('element_uid');

        Log::info("attackElement: richiesta ricevuta", [
            'entity_uid' => $entityUid,
            'element_uid' => $elementUid
        ]);

        $entity = Entity::query()
            ->where('uid', $entityUid)
            ->where('state', Entity::STATE_LIFE)
            ->first();

        if (!$entity) {
            return response()->json([
                'success' => false,
                'message' => 'Entity non trovata o non in vita',
            ], 404);
        }

        $player = Player::query()->find($entity->specie->player_id ?? null);
        if (!$player) {
            return response()->json([
                'success' => false,
                'message' => 'Player non trovato',
            ], 404);
        }

        // Trova l'elemento target
        $elementPosition = ElementHasPosition::query()
            ->where('uid', $elementUid)
            ->where('state', ElementHasPosition::STATE_LIFE)
            ->first();

        if (!$elementPosition) {
            return response()->json([
                'success' => false,
                'message' => 'Elemento non trovato o già morto',
            ], 404);
        }

        // Calcola il danno dell'entity (dal gene attack)
        $attackGenome = Genome::query()
            ->where('entity_id', $entity->id)
            ->whereHas('gene', fn ($q) => $q->where('key', Gene::KEY_ATTACK))
            ->first();

        $damage = 0;
        if ($attackGenome) {
            $attackInfo = EntityInformation::query()
                ->where('genome_id', $attackGenome->id)
                ->first();
            $damage = $attackInfo ? (int) $attackInfo->value : 0;
        }

        Log::info("Entity {$entityUid} attack damage: {$damage}");

        // Get element health
        $elementLifeInfo = ElementHasPositionInformation::query()
            ->where('element_has_position_id', $elementPosition->id)
            ->whereHas('gene', function ($q) {
                $q->where('key', Gene::KEY_LIFEPOINT);
            })
            ->with(['gene', 'elementHasPosition'])
            ->first();

        if (!$elementLifeInfo) {
            return response()->json([
                'success' => false,
                'message' => 'Elemento non ha punti vita',
            ], 422);
        }

        $newHealth = max(0, $elementLifeInfo->value - $damage);
        $elementLifeInfo->update(['value' => $newHealth]);

        Log::info("Element {$elementPosition->uid} health: {$elementLifeInfo->value} -> {$newHealth}");

        $elementDied = false;
        $items = [];

        if ($newHealth <= 0) {
            $elementDied = true;
            Log::info("Element {$elementPosition->uid} died!");

            // Set state to death
            $elementPosition->update(['state' => ElementHasPosition::STATE_DEATH]);

            // Add items to clear element from interface
            $sessionId = $player->actual_session_id;
            $fallbackElementUids = [
                $elementPosition->uid,
                $elementPosition->uid . '_panel',
                $elementPosition->uid . '_text_name',
                $elementPosition->uid . '_btn_attack',
                $elementPosition->uid . '_btn_attack_rect',
                $elementPosition->uid . '_btn_attack_text',
                $elementPosition->uid . '_btn_consume',
                $elementPosition->uid . '_btn_consume_rect',
                $elementPosition->uid . '_btn_consume_text',
            ];

            // Clear all gene progress bars for this element
            $elementHasPositionInformations = ElementHasPositionInformation::query()
                ->where('element_has_position_id', $elementPosition->id)
                ->with(['gene'])
                ->get();

            foreach ($elementHasPositionInformations as $elementHasPositionInformation) {
                $gene = $elementHasPositionInformation->gene;
                $progressBarUid = 'gene_progress_' . $gene->key . '_element_' . $elementPosition->uid;

                $fallbackElementUids[] = $progressBarUid . '_border';
                $fallbackElementUids[] = $progressBarUid . '_bar';
                $fallbackElementUids[] = $progressBarUid . '_text';
                $fallbackElementUids[] = $progressBarUid . '_range';
            }

            $idsToClear = $this->resolveDrawUidsForObject(
                $sessionId,
                $elementPosition->uid,
                $fallbackElementUids
            );

            foreach ($idsToClear as $uid) {
                $items[] = (new ObjectClear($uid, $sessionId))->get();
            }
        }

        // Assegna al player gli score configurati sull'elemento
        // (ElementHasPositionScore -> PlayerHasScore), come ultima cosa prima del response
        $awardedScores = [];
        if ($elementDied) {
            $elementScores = ElementHasPositionScore::query()
                ->where('element_has_position_id', $elementPosition->id)
                ->get();

            foreach ($elementScores as $elementScore) {
                $playerScore = PlayerHasScore::query()->firstOrNew([
                    'player_id' => $player->id,
                    'score_id' => $elementScore->score_id,
                ]);
                $playerScore->value = ($playerScore->value ?? 0) + (int) $elementScore->amount;
                $playerScore->save();

                $awardedScores[] = [
                    'score_id' => $elementScore->score_id,
                    'amount' => (int) $elementScore->amount,
                ];
            }
        }

        return response()->json([
            'success' => true,
            'damage' => $damage,
            'new_health' => $newHealth,
            'element_died' => $elementDied,
            'element_uid' => $elementPosition->uid,
            'element_tile_i' => $elementPosition->tile_i,
            'element_tile_j' => $elementPosition->tile_j,
            'awarded_scores' => $awardedScores,
            'items' => $items,
        ]);
    }

    private function dispatchNewEntitySpawnDraw(Request $request, Player $player, Entity $newEntity): void
    {
        $sessionId = $this->resolveSessionId($request, $player);
        if ($sessionId === '') {
            return;
        }

        try {
            $drawCommands = $this->buildEntityDrawItems($request, $player, $newEntity);

            $refreshPortsCode = $this->buildRefreshRemoteWebSocketsCode($player->id);
            if ($refreshPortsCode !== '') {
                $drawCommands[] = (new ObjectCode($refreshPortsCode, 1500))->get();
            }

            if (!empty($drawCommands)) {
                $requestId = Str::random(20);
                DrawRequest::query()->create([
                    'session_id' => $sessionId,
                    'request_id' => $requestId,
                    'player_id' => $player->id,
                    'items' => json_encode($drawCommands),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Unable to draw new spawned entity after division', [
                'entity_id' => $newEntity->id ?? null,
                'player_id' => $player->id,
                'session_id' => $sessionId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Costruisce gli items di draw (EntityDraw) per una entity appena creata,
     * senza creare DrawRequest: gli items vengono restituiti al chiamante.
     * Usato da division() (ritorno nella response) e da dispatchNewEntitySpawnDraw().
     */
    private function buildEntityDrawItems(Request $request, Player $player, Entity $newEntity): array
    {
        $sessionId = $this->resolveSessionId($request, $player);

        try {
            ObjectCache::buffer($sessionId);

            $newEntity = Entity::query()
                ->where('id', $newEntity->id)
                ->with(['specie', 'genomes.gene', 'genomes.entityInformations'])
                ->first();

            if (!$newEntity) {
                ObjectCache::flush($sessionId);

                return [];
            }

            $tileSize = Helper::TILE_SIZE;
            $originX = ($tileSize * (int) $newEntity->tile_j) + Helper::MAP_START_X;
            $originY = ($tileSize * (int) $newEntity->tile_i) + Helper::MAP_START_Y;

            $square = new Square('square_' . $newEntity->tile_i . '_' . $newEntity->tile_j);
            $square->setOrigin($originX, $originY);
            $square->setSize($tileSize);

            $entityDraw = new EntityDraw($newEntity, $square);

            $items = [];
            foreach ($entityDraw->getDrawItems() as $entityDrawItem) {
                $items[] = $this->drawMapGroupObject($entityDrawItem, $sessionId);
            }

            ObjectCache::flush($sessionId);

            return $items;
        } catch (\Throwable $e) {
            Log::warning('Unable to build draw items for new spawned entity', [
                'entity_id' => $newEntity->id ?? null,
                'player_id' => $player->id,
                'session_id' => $sessionId,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    public function checkObjective(Request $request, ObjectiveService $objectiveService): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $result = $objectiveService->dispatchObjectiveCheck($request);
        return response()->json($result['body'], $result['status']);
    }

    public function brain(Request $request, BrainScheduleService $brainScheduleService)
    {
        
        ini_set('memory_limit', '-1');

        $validated = $request->validate([
            'element_has_position_id' => ['required', 'integer'],
        ]);
        //$result = $brainScheduleService->enqueue((int) $validated['element_has_position_id']);
        //return response()->json($result['body'], $result['status']);
        return response()->json(['success' => true]);

    }

    public function finishBrainSchedule(Request $request, BrainScheduleService $brainScheduleService): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $validated = $request->validate([
            'element_has_position_id' => ['required', 'integer'],
        ]);

        $result = $brainScheduleService->finishLatest((int) $validated['element_has_position_id']);
        return response()->json($result['body'], $result['status']);
    }

    public function websocketInfo(Request $request, DockerContainerService $containerService): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $validated = $request->validate([
            'player_id' => ['required', 'integer'],
        ]);

        $playerId = (int) $validated['player_id'];
        $player = Player::find($playerId);

        if (!$player) {
            return response()->json(['success' => false, 'message' => 'Player not found'], 404);
        }

        $containerService->ensureWebSocketGatewayRunning();

        $entityIds = Entity::query()
            ->whereHas('specie', function ($query) use ($player) {
                $query->where('player_id', $player->id);
            })
            ->pluck('id')
            ->toArray();
        $entityUidsById = Entity::query()
            ->whereIn('id', $entityIds)
            ->pluck('uid', 'id')
            ->mapWithKeys(function ($uid, $id) {
                return [(string) $id => (string) $uid];
            })
            ->all();

        $elementHasPositionIds = ElementHasPosition::query()
            ->where('player_id', $player->id)
            ->pluck('id')
            ->toArray();

        $birthRegionId = (int) ($player->birth_region_id ?? 0);

        $containers = Container::query()
            ->whereNotNull('ws_port')
            ->where(function ($q) use ($entityIds, $birthRegionId, $player, $elementHasPositionIds) {
                if (!empty($entityIds)) {
                    $q->orWhere(function ($sq2) use ($entityIds) {
                        $sq2->where('parent_type', Container::PARENT_TYPE_ENTITY)
                            ->whereIn('parent_id', $entityIds);
                    });
                }
                if ($birthRegionId > 0) {
                    $q->orWhere(function ($sq2) use ($birthRegionId) {
                        $sq2->where('parent_type', Container::PARENT_TYPE_MAP)
                            ->where('parent_id', $birthRegionId);
                    });
                }
                $q->orWhere(function ($sq2) use ($player) {
                    $sq2->where('parent_type', Container::PARENT_TYPE_OBJECTIVE)
                        ->where('parent_id', $player->id);
                })->orWhere(function ($sq2) use ($player) {
                    $sq2->where('parent_type', Container::PARENT_TYPE_PLAYER)
                        ->where('parent_id', $player->id);
                })->orWhere(function ($sq2) use ($player) {
                    $sq2->where('parent_type', Container::PARENT_TYPE_SCORE)
                        ->where('parent_id', $player->id);
                })->orWhere(function ($sq2) use ($player) {
                    $sq2->where('parent_type', Container::PARENT_TYPE_EVOLUTION)
                        ->where('parent_id', $player->id);
                });
                if (!empty($elementHasPositionIds)) {
                    $q->orWhere(function ($sq2) use ($elementHasPositionIds) {
                        $sq2->where('parent_type', Container::PARENT_TYPE_ELEMENT_HAS_POSITION)
                            ->whereIn('parent_id', $elementHasPositionIds);
                    });
                }
            })
            ->get();

        $websocketHost = (string) config('remote_docker.docker_host_ip');

        $gatewayPort = (int) config('remote_docker.websocket_gateway_port', 9001);

        $containersData = $containers->map(function ($container) use ($websocketHost, $entityUidsById, $gatewayPort) {
            $uid = null;
            if ($container->parent_type === Container::PARENT_TYPE_ENTITY) {
                $uid = $entityUidsById[(string) $container->parent_id] ?? null;
            }

            $wsGatewayUrl = 'ws://' . $websocketHost . ':' . $gatewayPort . '/?port=' . $container->ws_port;

            return [
                'name' => $container->name,
                'type' => $container->parent_type,
                'id' => $container->parent_id,
                'uid' => $uid,
                'ws_port' => $container->ws_port,
                'ws_url' => $wsGatewayUrl,
                'ws_gateway_url' => $wsGatewayUrl,
            ];
        });

        return response()->json(['success' => true, 'host' => $websocketHost, 'containers' => $containersData]);
    }

    private function resolveDrawUidsForObject(string $sessionId, string $rootUid, array $fallbackUids = []): array
    {
        $uids = [];
        $rootObject = ObjectCache::find($sessionId, $rootUid);
        if (is_array($rootObject)) {
            $attributes = $rootObject['attributes'] ?? null;
            $cachedUids = is_array($attributes) ? ($attributes['uids'] ?? null) : null;
            if (is_array($cachedUids)) {
                foreach ($cachedUids as $uid) {
                    if (is_string($uid) && $uid !== '') {
                        $uids[] = $uid;
                    }
                }
            }
        }

        if (empty($uids)) {
            foreach ($fallbackUids as $uid) {
                if (is_string($uid) && $uid !== '') {
                    $uids[] = $uid;
                }
            }
        }

        if ($rootUid !== '') {
            $uids[] = $rootUid;
        }

        return array_values(array_unique($uids));
    }

    private function buildPlayerValuesResetCode(int $playerId, string $resetAction): string
    {
        $safePlayerId = max(0, $playerId);
        $jsPath = resource_path('js/function/player_values/reset.blade.php');
        if (is_file($jsPath)) {
            $jsContent = file_get_contents($jsPath);
            if ($jsContent !== false) {
                $jsContent = str_replace('__PLAYER_ID__', (string) $safePlayerId, $jsContent);
                $jsContent = str_replace('__RESET_ACTION__', addslashes($resetAction), $jsContent);
                return Helper::setCommonJsCode($jsContent, Str::random(20));
            }
        }

        return '';
    }

    /**
     * Genera l'objectcode che applica gli effetti del consumo di un elemento da
     * parte di un'entity: rewards sui geni dell'entity + scores al player.
     */
    public function buildApplyConsumeEffectsCode(string $entityUid, string $elementHasPositionUid, int $elementId): string
    {
        ini_set('memory_limit', '-1');
        $jsContent = File::get(resource_path('js/function/entity/apply_consume_effects.blade.php'));
        $jsContent = str_replace('__ENTITY_UID__', $entityUid, $jsContent);
        $jsContent = str_replace('__ELEMENT_HAS_POSITION_UID__', $elementHasPositionUid, $jsContent);
        $jsContent = str_replace('__ELEMENT_ID__', (string) $elementId, $jsContent);
        $jsContent = Helper::setCommonJsCode($jsContent, 'applyConsumeEffects_' . Str::random(20));

        return $jsContent;
    }

    public function buildApplyElementGeneEffectsCode(string $elementHasPositionUid, string $targetElementHasPositionUid): string
    {
        ini_set('memory_limit', '-1');
        $jsContent = File::get(resource_path('js/function/element/apply_gene_effects.blade.php'));
        $jsContent = str_replace('__ELEMENT_HAS_POSITION_UID__', $elementHasPositionUid, $jsContent);
        $jsContent = str_replace('__TARGET_ELEMENT_HAS_POSITION_UID__', $targetElementHasPositionUid, $jsContent);
        $jsContent = Helper::setCommonJsCode($jsContent, 'applyElementGeneEffects_' . Str::random(20));

        return $jsContent;
    }

    private function buildRefreshRemoteWebSocketsCode(int $playerId): string
    {
        $safePlayerId = max(0, $playerId);
        $jsPath = resource_path('js/function/entity/refresh_websocket_ports.blade.php');
        if (is_file($jsPath)) {
            $jsContent = file_get_contents($jsPath);
            if ($jsContent !== false) {
                $jsContent = str_replace('__PLAYER_ID__', (string) $safePlayerId, $jsContent);
                return Helper::setCommonJsCode($jsContent, Str::random(20));
            }
        }

        return "if (typeof fetchAndConnectRemoteSockets === 'function') { fetchAndConnectRemoteSockets($safePlayerId); }";
    }

    private function drawMapGroupObject($objectOrArray, string $sessionId): array
    {
        $objectArray = is_array($objectOrArray) ? $objectOrArray : $objectOrArray->buildJson();
        $objectArray = ScrollGroup::attach($objectArray, Helper::MAP_SCROLL_GROUP_MAIN);

        $drawObject = new ObjectDraw($objectArray, $sessionId);
        return $drawObject->get();
    }

    private function buildEntityCoordinatesTextUpdate(string $entityUid, string $sessionId, int $tileI, int $tileJ, int $sleep = 0): array
    {
        $textUid = $entityUid . '_text_row_2';
        $updateObject = new ObjectUpdate($textUid, $sessionId, $sleep);
        $updateObject->setAttributes('text', 'I: ' . $tileI . ' - J: ' . $tileJ);

        return $updateObject->get();
    }

    private function resolveSessionId(Request $request, Player $player): string
    {
        $requested = $request->input('session_id');
        if (is_string($requested) && trim($requested) !== '') {
            return $requested;
        }
        if (!empty($player->actual_session_id)) {
            return (string) $player->actual_session_id;
        }
        return 'init_session_id';
    }

    public function getPlayerContainerData(Request $request, DockerContainerService $containerService): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $validated = $request->validate([
            'player_id' => ['required', 'integer'],
        ]);

        $player = Player::with('user')->find($validated['player_id']);
        if (!$player) {
            return response()->json(['success' => false, 'message' => 'Player not found'], 404);
        }

        // Recuperiamo i container associati al player (Player, Entity, Map, Objective, ElementHasPosition)
        $entityIds = \App\Models\Entity::whereHas('specie', fn($q) => $q->where('player_id', $player->id))->pluck('id')->toArray();
        $elementHasPositionIds = \App\Models\ElementHasPosition::where('player_id', $player->id)->pluck('id')->toArray();
        $birthRegionId = (int) ($player->birth_region_id ?? 0);

        $containers = \App\Models\Container::where(function ($q) use ($player, $entityIds, $elementHasPositionIds, $birthRegionId) {
            $q->where('parent_type', \App\Models\Container::PARENT_TYPE_PLAYER)
                ->where('parent_id', $player->id);

            $q->orWhere(function ($sq) use ($player) {
                $sq->where('parent_type', \App\Models\Container::PARENT_TYPE_CACHE_SYNC)
                    ->where('parent_id', $player->id);
            });

            if (!empty($entityIds)) {
                $q->orWhere(function ($sq) use ($entityIds) {
                    $sq->where('parent_type', \App\Models\Container::PARENT_TYPE_ENTITY)
                        ->whereIn('parent_id', $entityIds);
                });
            }

            if (!empty($elementHasPositionIds)) {
                $q->orWhere(function ($sq) use ($elementHasPositionIds) {
                    $sq->where('parent_type', \App\Models\Container::PARENT_TYPE_ELEMENT_HAS_POSITION)
                        ->whereIn('parent_id', $elementHasPositionIds);
                });
            }

            if ($birthRegionId > 0) {
                $q->orWhere(function ($sq) use ($birthRegionId) {
                    $sq->where('parent_type', \App\Models\Container::PARENT_TYPE_MAP)
                        ->where('parent_id', $birthRegionId);
                });
            }
        })->get();

        $data = [
            'email' => $player->user->email ?? 'N/A',
            'containers' => []
        ];

        foreach ($containers as $container) {
            $dockerName = $container->container_id;
            if (!$dockerName)
                continue;

            $status = $containerService->getContainerStatus($dockerName);
            $stats = ($status === 'running') ? $containerService->getContainerStats($dockerName) : [];

            $data['containers'][] = [
                'id' => $container->id,
                'name' => $container->name,
                'type' => $container->parent_type,
                'docker_name' => $dockerName,
                'status' => $status,
                'stats' => $stats,
                'ws_port' => $container->ws_port,
            ];
        }

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function containerAction(Request $request, DockerContainerService $containerService): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $validated = $request->validate([
            'container_id' => ['required', 'integer'],
            'action' => ['required', 'string', 'in:restart,recreate,stop,start'],
        ]);

        $container = \App\Models\Container::find($validated['container_id']);
        if (!$container) {
            return response()->json(['success' => false, 'message' => 'Container not found'], 404);
        }

        $dockerId = $container->container_id;
        $action = $validated['action'];

        try {
            switch ($action) {
                case 'restart':
                    $containerService->restartContainerById($dockerId);
                    break;
                case 'stop':
                    $containerService->stopContainerById($dockerId);
                    break;
                case 'start':
                    $containerService->startContainerById($dockerId);
                    break;
                case 'recreate':
                    $recreated = $containerService->recreateContainer($container, false);
                    if (!$recreated) {
                        return response()->json(['success' => false, 'message' => 'Ricreazione container fallita'], 500);
                    }
                    break;
            }
            return response()->json(['success' => true, 'message' => "Azione $action eseguita con successo"]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function recreateAllPlayerContainers(Request $request, DockerContainerService $containerService): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        set_time_limit(300); // 5 minutes timeout

        $validated = $request->validate([
            'player_id' => ['required', 'integer', 'exists:players,id'],
        ]);

        $player = Player::find($validated['player_id']);
        if (!$player) {
            return response()->json(['success' => false, 'message' => 'Player not found'], 404);
        }

        try {
            $newContainers = $containerService->recreateAllPlayerContainers($player, false);
            
            return response()->json([
                'success' => true, 
                'message' => 'Container ricreati con successo (non avviati)',
                'count' => count($newContainers)
            ]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function syncObjectCache(Request $request, DockerContainerService $containerService): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $validated = $request->validate([
            'player_id' => ['required', 'integer'],
        ]);

        $player = Player::find($validated['player_id']);
        if (!$player) {
            return response()->json(['success' => false, 'message' => 'Player not found'], 404);
        }

        $sessionId = trim((string) ($player->actual_session_id ?? ''));
        if ($sessionId === '') {
            return response()->json(['success' => true, 'message' => 'No active session']);
        }

        try {
            $disk = \Illuminate\Support\Facades\Storage::disk('object_cache');
            $fileName = ObjectCache::volumeCachePath($sessionId);
            $diskFileName = 'object_cache_player_' . $player->id . '.json';

            if (!$disk->exists($diskFileName)) {
                return response()->json(['success' => true, 'message' => 'No object cache file to sync']);
            }

            $content = $disk->get($diskFileName);
            $containerService->writePlayerVolumeFile($player, $fileName, $content);

            return response()->json(['success' => true, 'message' => 'Object cache synced to volume']);
        } catch (\Throwable $e) {
            \Log::error('ObjectCache sync failed', [
                'player_id' => $player->id,
                'session_id' => $sessionId,
                'error' => $e->getMessage(),
            ]);
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Autosave del frontend: riceve player_id + session_id + items e li salva
     * nello STESSO file usato da syncObjectCache
     * (object-cache/object_cache_player_{id}.json), sia su disk locale
     * che nel volume Docker del player.
     * Chiamata dal timer del frontend ogni 10s quando l'utente è loggato.
     */
    public function savePlayerItems(Request $request, DockerContainerService $containerService): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');

        Log::info('[savePlayerItems] richiesta ricevuta', [
            'ip' => $request->ip(),
            'player_id' => $request->input('player_id'),
            'session_id' => $request->input('session_id'),
            'items_count' => is_array($request->input('items')) ? count($request->input('items')) : null,
            'content_length' => $request->server('CONTENT_LENGTH'),
        ]);

        $validated = $request->validate([
            'player_id' => ['required', 'integer', 'exists:players,id'],
            'session_id' => ['required', 'string'],
            'items' => ['required', 'array'],
        ]);

        $player = Player::find($validated['player_id']);
        if (!$player) {
            return response()->json(['success' => false, 'message' => 'Player not found'], 404);
        }

        $sessionId = $validated['session_id'];

        try {
            // Stesso formato di ObjectCache::all(): mappa uid => object.
            $map = [];
            foreach ($validated['items'] as $item) {
                if (is_array($item) && isset($item['uid']) && is_string($item['uid']) && $item['uid'] !== '') {
                    $map[$item['uid']] = $item;
                }
            }

            $content = json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            // 1. Stesso file su disk locale letto da syncObjectCache.
            $diskFileName = 'object_cache_player_' . $player->id . '.json';
            Storage::disk('object_cache')->put($diskFileName, $content);

            // 2. Stesso file nel volume Docker del player.
            $fileName = ObjectCache::volumeCachePath($sessionId);
            $containerService->writePlayerVolumeFile($player, $fileName, $content);

            return response()->json([
                'success' => true,
                'message' => 'Items salvati nello stesso file di cache nel volume Docker',
                'player_id' => $player->id,
                'path' => $fileName,
                'items_count' => count($map),
            ]);
        } catch (\Throwable $e) {
            Log::error('Autosave items su volume fallito', [
                'player_id' => $player->id,
                'session_id' => $sessionId,
                'error' => $e->getMessage(),
            ]);
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Rinomina checkDegradation in checkEntityDegradation
     */
    public function checkEntityDegradation(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $entityUid = $request->entity_uid;

        Log::info("checkEntityDegradation called for Entity: {$entityUid}");

        $entity = Entity::query()->where('uid', $entityUid)->first();
        if (!$entity) {
            return response()->json(['success' => false, 'message' => 'Entity not found']);
        }

        $entityChimicalElements = EntityChimicalElement::query()
            ->where('entity_id', $entity->id)
            ->with('playerRuleChimicalElement')
            ->get();

        foreach ($entityChimicalElements as $entityChimicalElement) {
            $playerRule = $entityChimicalElement->playerRuleChimicalElement;

            if (!$playerRule || !$playerRule->degradable) {
                continue;
            }

            $percentage = $playerRule->percentage_degradation ?? 0;
            $quantity = $playerRule->quantity_tick_degradation ?? 0;

            if ($quantity > 0 && $percentage > 0) {
                if (Helper::chance($percentage)) {
                    $currentValue = (int) $entityChimicalElement->value;
                    $min = (int) $playerRule->min;
                    $max = (int) $playerRule->max;
                    $newValue = max($min, min($max, $currentValue - $quantity));

                    $entityChimicalElement->value = $newValue;
                    $entityChimicalElement->save();

                    Log::info("Degradation applied for entity_chimical_element_id: {$entityChimicalElement->id}, old: {$currentValue}, new: {$newValue}");
                }
            }
        }

        return response()->json(['success' => true, 'message' => 'Degradation check completed']);
    }

    /**
     * Gestisce il controllo della degradazione per gli elementi
     */
    public function checkElementDegradation(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $elementHasPositionUid = $request->element_has_position_uid;

        Log::info("checkElementDegradation called for ElementHasPosition: {$elementHasPositionUid}");

        $elementHasPosition = ElementHasPosition::query()->where('uid', $elementHasPositionUid)->first();
        if (!$elementHasPosition) {
            return response()->json(['success' => false, 'message' => 'ElementHasPosition not found']);
        }

        $elementChimicalElements = ElementHasPositionChimicalElement::query()
            ->where('element_has_position_id', $elementHasPosition->id)
            ->with('elementHasPositionRuleChimicalElement')
            ->get();

        foreach ($elementChimicalElements as $elementChimicalElement) {
            $rule = $elementChimicalElement->elementHasPositionRuleChimicalElement;

            if (!$rule || !$rule->degradable) {
                continue;
            }

            $percentage = $rule->percentage_degradation ?? 0;
            $quantity = $rule->quantity_tick_degradation ?? 0;

            if ($quantity > 0 && $percentage > 0) {
                if (Helper::chance($percentage)) {
                    $currentValue = (float) $elementChimicalElement->value;
                    $min = (int) $rule->min;
                    $max = (int) $rule->max;
                    $newValue = max($min, min($max, $currentValue - $quantity));

                    $elementChimicalElement->value = $newValue;
                    $elementChimicalElement->save();

                    Log::info("Element degradation applied for element_chimical_element_id: {$elementChimicalElement->id}, old: {$currentValue}, new: {$newValue}");
                }
            }
        }

        return response()->json(['success' => true, 'message' => 'Element degradation check completed']);
    }

    /**
     * Effetti del consumo di un elemento da parte di un'entity (flusso container
     * entity: comando 'consume' -> objectcode -> questo endpoint).
     *
     * 1) applica ai geni dell'entity i rewards dell'elemento consumato;
     * 2) ASSEGNA al player proprietario dell'entity i scores dell'elemento
     *    (ElementHasPositionScore -> PlayerHasScore), con lo stesso meccanismo
     *    usato da attackElement() quando un elemento muore.
     *
     * Va chiamata PRIMA che l'elemento venga eliminato dal DB: i rewards e gli
     * scores sono letti dall'elemento, che deve quindi esistere ancora.
     */
    public function applyConsumeEffects(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $entityUid = $request->entity_uid;

        $entity = Entity::query()->where('uid', $entityUid)->first();
        if (!$entity) {
            return response()->json(['success' => false, 'message' => 'Entity not found']);
        }

        $elementHasPositionUid = $request->element_has_position_uid;
        $elementHasPosition = ElementHasPosition::where('uid', $elementHasPositionUid)->first();

        if (!$elementHasPosition) {
            Log::warning("applyConsumeEffects: elemento non trovato", ['element_uid' => $elementHasPositionUid]);
            return response()->json(['success' => false, 'message' => 'Element not found']);
        }

        // --- 1) Effetti sui geni dell'entity ---
        $elementEffects = $elementHasPosition->rewards->map(function ($r) {
            return (object) [
                'gene_id' => $r->gene_id,
                'effect' => $r->effect
            ];
        });

        foreach ($elementEffects as $effect) {
            $gene = Gene::find($effect->gene_id);
            if (!$gene)
                continue;

            $genome = Genome::query()
                ->where('entity_id', $entity->id)
                ->where('gene_id', $gene->id)
                ->first();

            if ($genome) {
                $entityInfo = EntityInformation::query()->where('genome_id', $genome->id)->first();
                if ($entityInfo) {
                    $oldValue = $entityInfo->value;
                    $newValue = $oldValue + $effect->effect;

                    $min = $genome->min;
                    $max = $genome->max + ($genome->modifier ?? 0);
                    $newValue = max($min, min($max, $newValue));

                    if ($newValue !== $oldValue) {
                        $entityInfo->update(['value' => $newValue]);
                    }
                }
            }
        }

        return response()->json([
            'success' => true,
            'player_id' => $playerId,
            'awarded_scores' => $awardedScores,
        ]);
    }

    /**
     * Elimina dal DB l'ElementHasPosition indicato da uid (o element_has_position_uid).
     *
     * Utilizzata dal flusso consume del container entity DOPO che la ricompensa
     * e' stata applicata con apply_gene_effects: l'elemento non esiste piu', quindi
     * non va solo segnato come morto (state = DEATH) ma rimosso.
     *
     * Tutte le tabelle figlie (information, scores, rewards, brains, chimical
     * elements, neuron circuits, details, body, components, brain_schedules)
     * hanno onDelete('cascade') su element_has_position_id, quindi la delete
     * del record porta via anche i dati collegati.
     *
     * Nessuna operazione Docker: la gestione dei container resta a carico del
     * chiamante (cfr. StopElementHasPositionContainersJob usato da attackElement).
     */
    public function deleteElementHasPosition(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');

        $elementUid = $request->input('element_has_position_uid') ?: $request->input('element_uid');

        if (!$elementUid) {
            return response()->json([
                'success' => false,
                'message' => 'element_has_position_uid is required',
            ], 422);
        }

        $elementPosition = ElementHasPosition::query()->where('uid', $elementUid)->first();

        if (!$elementPosition) {
            Log::warning("deleteElementHasPosition: elemento non trovato", ['element_uid' => $elementUid]);

            // Idempotente: l'elemento e' gia' stato eliminato.
            return response()->json([
                'success' => true,
                'message' => 'Elemento gia\' eliminato',
                'element_uid' => $elementUid,
                'deleted' => false,
            ]);
        }

        $elementPositionId = $elementPosition->id;

        $elementPosition->delete();

        Log::info("ElementHasPosition {$elementUid} (id {$elementPositionId}) eliminato dal DB");

        return response()->json([
            'success' => true,
            'message' => 'Elemento eliminato',
            'element_uid' => $elementUid,
            'element_has_position_id' => $elementPositionId,
            'deleted' => true,
        ]);
    }

    public function applyElementGeneEffects(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $elementHasPositionUid = $request->element_has_position_uid;

        $elementHasPosition = ElementHasPosition::query()->where('uid', $elementHasPositionUid)->first();

        $targetElementHasPositionUid = $request->target_element_has_position_uid;
        $targetHasPosition = ElementHasPosition::where('uid', $targetElementHasPositionUid)->first();
        $elementEffects = $targetHasPosition ? $targetHasPosition->rewards->map(function ($r) {
            return (object) [
                'gene_id' => $r->gene_id,
                'effect' => $r->effect
            ];
        }) : [];

        foreach ($elementEffects as $effect) {
            $gene = Gene::find($effect->gene_id);
            if (!$gene)
                continue;

            $info = ElementHasPositionInformation::query()
                ->where('element_has_position_id', $elementHasPosition->id)
                ->where('gene_id', $gene->id)
                ->first();

            if ($info) {
                $oldValue = $info->value;
                $newValue = $oldValue + $effect->effect;

                $min = $info->min;
                $max = $info->max + ($info->modifier ?? 0);
                $newValue = max($min, min($max, $newValue));

                if ($newValue !== $oldValue) {
                    $info->update(['value' => $newValue]);
                }
            }
        }

        return response()->json(['success' => true]);
    }

    public function updateElementInformation(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $updateItemsJson = $request->input('update_items');
        if (empty($updateItemsJson)) {
            return response()->json(['success' => false, 'message' => 'update_items is required']);
        }

        $updateItems = json_decode($updateItemsJson, true);
        if (!is_array($updateItems)) {
            return response()->json(['success' => false, 'message' => 'Invalid update_items format']);
        }

        foreach ($updateItems as $item) {
            $id = $item['id'] ?? null;
            $attributes = $item['attributes'] ?? [];

            if ($id === null || empty($attributes)) {
                continue;
            }

            $elementInfo = ElementHasPositionInformation::find($id);
            if ($elementInfo) {
                $elementInfo->update($attributes);
            }
        }

        return response()->json(['success' => true]);
    }

    private function buildUpdateElementCode(array $updateItems): string
    {
        if (empty($updateItems)) {
            return '';
        }

        $updateItemsJson = json_encode($updateItems);
        $jsPath = resource_path('js/function/element/update_info.blade.php');
        if (is_file($jsPath)) {
            $jsContent = file_get_contents($jsPath);
            if ($jsContent !== false) {
                $jsContent = str_replace('__UPDATE_ITEMS__', $updateItemsJson, $jsContent);
                return Helper::setCommonJsCode($jsContent, Str::random(20));
            }
        }

        return '';
    }

    public function updateEntityInformation(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $updateItemsJson = $request->input('update_items');
        if (empty($updateItemsJson)) {
            return response()->json(['success' => false, 'message' => 'update_items is required']);
        }

        $updateItems = json_decode($updateItemsJson, true);
        if (!is_array($updateItems)) {
            return response()->json(['success' => false, 'message' => 'Invalid update_items format']);
        }

        foreach ($updateItems as $item) {
            $id = $item['id'] ?? null;
            $attributes = $item['attributes'] ?? [];

            if ($id === null || empty($attributes)) {
                continue;
            }

            $entityInfo = EntityInformation::find($id);
            if ($entityInfo) {
                $entityInfo->update($attributes);
            }
        }

        return response()->json(['success' => true]);
    }

    private function buildUpdateEntityInfoCode(array $updateItems): string
    {
        if (empty($updateItems)) {
            return '';
        }

        $updateItemsJson = json_encode($updateItems);
        $jsPath = resource_path('js/function/entity/update_info.blade.php');
        if (is_file($jsPath)) {
            $jsContent = file_get_contents($jsPath);
            if ($jsContent !== false) {
                $jsContent = str_replace('__UPDATE_ITEMS__', $updateItemsJson, $jsContent);
                return Helper::setCommonJsCode($jsContent, Str::random(20));
            }
        }

        return '';
    }

    public function updateInformation(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $updateItemsJson = $request->input('update_items');

        if (empty($updateItemsJson)) {
            return response()->json(['success' => false, 'message' => 'update_items is required']);
        }

        $updateItems = json_decode($updateItemsJson, true);
        if (!is_array($updateItems)) {
            return response()->json(['success' => false, 'message' => 'Invalid update_items format']);
        }

        Log::info('updateInformation', [
            'updateItems' => $updateItems
        ]);

        foreach ($updateItems as $item) {
            $id = $item['id'] ?? null;
            $type = $item['type'] ?? 'entity';
            $attributes = $item['attributes'] ?? [];

            if ($id === null || empty($attributes)) {
                continue;
            }

            if ($type === 'element') {
                $elementInfo = ElementHasPositionInformation::find($id);
                if ($elementInfo) {
                    $elementInfo->update($attributes);
                }
            } else {
                $entityInfo = EntityInformation::find($id);
                if ($entityInfo) {
                    $entityInfo->update($attributes);
                }
            }
        }

        return response()->json(['success' => true]);
    }

    /**
     * Get tiles for a player's birth region.
     */
    public function getBirthRegionTiles(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $validated = $request->validate([
            'player_id' => ['required', 'integer', 'exists:players,id'],
        ]);

        $player = Player::with('birthRegion')->find($validated['player_id']);
        if (!$player || !$player->birthRegion) {
            return response()->json(['success' => false, 'message' => 'Player or Birth Region not found'], 404);
        }

        $tiles = Helper::getBirthRegionTiles($player->birthRegion);

        return response()->json([
            'success' => true,
            'tiles' => $tiles->values()->toArray(),
            'width' => (int) $player->birthRegion->width,
            'height' => (int) $player->birthRegion->height
        ]);
    }

    public function createElementHasPosition(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $request->validate([
            'player_id' => 'required|integer|exists:players,id',
            'element_id' => 'required|integer|exists:elements,id',
            'tile_i' => 'required|integer|min:0',
            'tile_j' => 'required|integer|min:0',
        ]);

        $playerId = $request->input('player_id');
        $elementId = $request->input('element_id');
        $tileI = $request->input('tile_i');
        $tileJ = $request->input('tile_j');

        // Check that the element is interactive
        $element = \App\Models\Element::find($elementId);
        if (!$element || !$element->isInteractive()) {
            return response()->json([
                'success' => false,
                'message' => 'Elemento non valido o non interattivo.'
            ], 422);
        }

        // Check that the tile is within the player's birth region
        $player = \App\Models\Player::find($playerId);
        if (!$player || !$player->birthRegion) {
            return response()->json([
                'success' => false,
                'message' => 'Player o regione di nascita non trovati.'
            ], 422);
        }

        $birthRegionTiles = \App\Helper\Helper::getBirthRegionTiles($player->birthRegion);
        $validTile = $birthRegionTiles->where('i', $tileI)->where('j', $tileJ)->first();
        if (!$validTile) {
            return response()->json([
                'success' => false,
                'message' => 'La posizione specificata non è valida per la regione di nascita.'
            ], 422);
        }

        // Check if an ElementHasPosition already exists at this tile for this player
        $existing = \App\Models\ElementHasPosition::query()
            ->where('player_id', $playerId)
            ->where('element_id', $elementId)
            ->where('state', \App\Models\ElementHasPosition::STATE_LIFE)
            ->where('tile_i', $tileI)
            ->where('tile_j', $tileJ)
            ->first();

        if ($existing) {
            return response()->json([
                'success' => false,
                'message' => 'Un elemento interattivo esiste già in questa posizione.'
            ], 422);
        }

        // Create the ElementHasPosition
        $elementHasPosition = \App\Models\ElementHasPosition::create([
            'player_id' => $playerId,
            'session_id' => 'session_' . time(),
            'birth_region_id' => $player->birth_region_id,
            'element_id' => $elementId,
            'uid' => (string) \Illuminate\Support\Str::uuid(),
            'tile_i' => $tileI,
            'tile_j' => $tileJ,
            'is_manual' => true
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Elemento interattivo creato con successo.',
            'data' => [
                'id' => $elementHasPosition->id,
                'uid' => $elementHasPosition->uid,
                'player_id' => $elementHasPosition->player_id,
                'element_id' => $elementHasPosition->element_id,
                'tile_i' => $elementHasPosition->tile_i,
                'tile_j' => $elementHasPosition->tile_j,
            ],
        ]);
    }
    
    public function createAlert(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');
        $validated = $request->validate([
            'player_id' => ['required', 'integer', 'exists:players,id'],
            'title' => ['required', 'string'],
            'body' => ['required', 'string'],
            'type' => ['nullable', 'string', 'in:info,warning,error,success'],
        ]);

        $typeMap = [
            'info' => \App\Models\Alert::TYPE_INFO,
            'warning' => \App\Models\Alert::TYPE_WARNING,
            'error' => \App\Models\Alert::TYPE_ERROR,
            'success' => \App\Models\Alert::TYPE_SUCCESS,
        ];

        $typeValue = $typeMap[$validated['type'] ?? 'info'] ?? \App\Models\Alert::TYPE_INFO;

        \App\Models\Alert::create([
            'player_id' => (int) $validated['player_id'],
            'title' => $validated['title'],
            'body' => $validated['body'],
            'type' => $typeValue,
        ]);

        return response()->json(['success' => true, 'message' => 'Alert created']);
    }

    /**
     * Salva i dati di evoluzione ricevuti dal container Docker "Evolution".
     *
     * Il container espone un WebSocket con il comando 'save': quando riceve
     * il comando con un JSON, inoltra il JSON a questa API (evolution/save).
     * Il JSON ricevuto viene passato interamente a EvolutionSaveJob (in coda),
     * che si occupa di colorare le zone sull'immagine dell'Entity secondo il
     * JSON e di salvare il file (disco evolution_paths) e il record EvolutionPath.
     */
    public function evolutionSave(Request $request): \Illuminate\Http\JsonResponse
    {
        ini_set('memory_limit', '-1');

        $playerId = (int) ($request->input('player_id') ?? $request->input('playerId') ?? 0);
        $payload = $request->except(['_token']);

        // Controllo costo evoluzione: il numero di step arriva dal client
        // (stesso conteggio mostrato nel contatore della modal), il costo
        // per step e lo Score usato vengono dai Settings.
        $evolutionScoreId = (int) \App\Models\Setting::getValue(\App\Models\Setting::KEY_EVOLUTION_SCORE, '0');
        $stepCost = (int) \App\Models\Setting::getValue(\App\Models\Setting::KEY_EVOLUTION_STEP_COST, '10');
        $steps = max(0, (int) ($payload['steps'] ?? 0));
        $totalCost = $steps * $stepCost;

        if ($playerId > 0 && $evolutionScoreId > 0 && $totalCost > 0) {
            $available = (int) (PlayerHasScore::query()
                ->where('player_id', $playerId)
                ->where('score_id', $evolutionScoreId)
                ->value('value') ?? 0);

            if ($available < $totalCost) {
                \App\Models\Alert::create([
                    'player_id' => $playerId,
                    'title'     => 'Punteggio insufficiente',
                    'body'      => 'Evoluzione non avviata: servono ' . $totalCost . ' punti (' . $steps . ' step x ' . $stepCost . ') ma ne hai ' . $available . '.',
                    'type'      => \App\Models\Alert::TYPE_WARNING,
                ]);

                return response()->json([
                    'success'   => false,
                    'message'   => 'Punteggio insufficiente',
                    'required'  => $totalCost,
                    'available' => $available,
                    'player_id' => $playerId,
                ], 422);
            }

            // Scala il costo dell'evoluzione dal punteggio selezionato
            PlayerHasScore::query()
                ->where('player_id', $playerId)
                ->where('score_id', $evolutionScoreId)
                ->decrement('value', $totalCost);
        }

        // Tutto il JSON viene passato al job: il log avviene dentro il job
        EvolutionSaveJob::dispatch($playerId, $payload);

        return response()->json([
            'success' => true,
            'message' => 'Evolution data received (queued)',
            'player_id' => $playerId,
        ]);
    }
}
