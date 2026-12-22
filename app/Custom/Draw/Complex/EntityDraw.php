<?php

namespace App\Custom\Draw\Complex;

use App\Custom\Draw\Primitive\BasicDraw;
use App\Custom\Draw\Primitive\Circle;
use App\Custom\Draw\Primitive\Image;
use App\Custom\Draw\Primitive\Rectangle;
use App\Custom\Draw\Primitive\Square;
use App\Custom\Draw\Primitive\Text;
use App\Custom\Draw\Primitive\Line;
use App\Custom\Draw\Complex\BarGeneDraw;
use App\Helper\Helper;
use App\Custom\Colors;
use App\Models\Entity;
use App\Models\Gene;
use App\Models\Container;
use App\Models\EntityChimicalElement;
use App\Models\EntityInformation;
use App\Models\PlayerValue;
use Illuminate\Support\Str;
use App\Custom\Draw\Support\ScrollGroup;
use Illuminate\Support\Facades\Log;

class EntityDraw
{

    private Entity $dbEntity;
    private Square $square;
    private array $drawItems;
    private bool $checkDrawButton;
    public function getDrawItems(): array
    {
        return $this->drawItems;
    }

    public function __construct(Entity $dbEntity, Square $square, bool $checkDrawButton = true) {
        $this->dbEntity = $dbEntity;
        $this->square = $square;
        $this->drawItems = [];
        $this->checkDrawButton = $checkDrawButton;
        $this->build();
    }
    private function getGenomes() {

        $dbEntity = $this->dbEntity;
        $dbEntity->genomes->map(function ($genome) {
            $genome->gene_key = $genome->gene->key;
            $genome->gene_name = $genome->gene->name;
            $genome->gene_value = $genome->entityInformations[0]->value;
            return $genome;
        });

        return $dbEntity->genomes;

    }

    private function getGene($genomes, $key) {
        $value = 0;
        $genome = collect($genomes)->where('gene_key', $key)->first();
        if ($genome !== null) {
            $value = $genome['gene_value'];
        }
        return $value;
    }

    private function getColor() {

        $genomes = $this->getGenomes();

        $red = $this->getGene($genomes, Gene::KEY_RED_TEXTURE);
        $green = $this->getGene($genomes, Gene::KEY_GREEN_TEXTURE);
        $blue = $this->getGene($genomes, Gene::KEY_BLUE_TEXTURE);

        $rgbDecimal = ($red << 16) | ($green << 8) | $blue;
        $hexColorString = str_pad(dechex($rgbDecimal), 6, '0', STR_PAD_LEFT);
        return "0x" . strtoupper($hexColorString);

    }

    private function build(): void
    {

        $dbEntity = $this->dbEntity;
        $square = $this->square;
        $size = Helper::TILE_SIZE;

        $centerSquare = $square->getCenter();

        //Body
        $entitySize = 32;
        $imageUrl = \Illuminate\Support\Facades\Storage::disk('entity_images')->url($dbEntity->image);
        $entityImage = new Image($dbEntity->uid);
        $entityImage->setOrigin($centerSquare['x'], $centerSquare['y']);
        $entityImage->setSize($entitySize, $entitySize);
        $entityImage->setSrc($imageUrl);
        $entityImage->setCenterAnchor(true);
        // L'entity deve stare sopra i tile e sopra il path disegnato durante il
        // movimento (PATH_Z_INDEX = 9000 nel container docker/entity), ma sotto
        // i bottoni di navigazione mappa (15000) e le modali (20000).
        $entityImage->addAttributes('z_index', 9500);

        $jsPathClickEntity = resource_path('js/function/entity/click_entity.blade.php');
        $jsContentClickEntity = file_get_contents($jsPathClickEntity);
        $gatewayBaseUrl = 'ws://' . (string) config('remote_docker.docker_host_ip') . ':' . (int) config('remote_docker.websocket_gateway_port', 9001) . '/?port=';
        $jsContentClickEntity = str_replace('__gateway_base__', $gatewayBaseUrl, $jsContentClickEntity);
        $playerContainer = Container::query()
            ->where('parent_type', Container::PARENT_TYPE_PLAYER)
            ->where('parent_id', $dbEntity->specie->player_id)
            ->first();
        $playerWsPort = $playerContainer ? $playerContainer->ws_port : null;

        $container = Container::query()
            ->where('parent_type', Container::PARENT_TYPE_ENTITY)
            ->where('parent_id', $dbEntity->id)
            ->first();
        Log::info('EntityDraw: container', ['container' => $container]);
        $wsPort = $container ? $container->ws_port : null;
        Log::info($wsPort);

        $jsContentClickEntity = str_replace('__player_port__', $playerWsPort, $jsContentClickEntity);
        $jsContentClickEntity = Helper::setCommonJsCode($jsContentClickEntity, Str::random(20));

        $entityImage->setInteractive(BasicDraw::INTERACTIVE_POINTER_DOWN, $jsContentClickEntity);
        foreach ($dbEntity->getFieldAttributes() as $key => $value) {
            $entityImage->addAttributes($key, $value);
        }
        $entityImage->addAttributes('ws_port', $wsPort);
        $entityImage->addAttributes('player_port', $playerWsPort);

        // TileDraw dedicato alla posizione: memorizza tile_i/tile_j/map_detail_id
        // e viene aggiornato a ogni step del movimento dal container entity.
        // movement_ws legge da qui per calcolare il target corrente.
        $positionTile = new Rectangle($dbEntity->uid.'_position_tile');
        $positionTile->setOrigin($centerSquare['x'], $centerSquare['y']);
        $positionTile->setSize(1, 1);
        $positionTile->setColor(Colors::WHITE);
        $positionTile->setRenderable(false);
        $positionTile->addAttributes('tile_i', (int) $dbEntity->tile_i);
        $positionTile->addAttributes('tile_j', (int) $dbEntity->tile_j);
        $positionTile->addAttributes('map_detail_id', (int) ($dbEntity->map_detail_id ?? 0));

        //Panel
        $panelX = $centerSquare['x'] + ($size / 3);
        $panelY = $centerSquare['y'] + ($size / 3);

        $panel = new Rectangle($dbEntity->uid.'_panel');
        $panel->setOrigin($panelX, y: $panelY);
        $panel->setSize(400, 800);
        $panel->setColor(Colors::WHITE);
        $panel->setRenderable(false);

        // When force-drawing buttons (checkDrawButton=false), signal JS to skip visibility checks
        if (!$this->checkDrawButton) {
            $panel->addAttributes('force_draw_buttons', true);
        }

        //Text
        $panelX += 10;
        $panelY += 10;
        $text1 = new Text($dbEntity->uid.'_text_row_1');
        $text1->setFontSize(22);
        $text1->setOrigin($panelX, $panelY);
        $text1->setText("UID: " . $dbEntity->uid);
        $text1->setRenderable(false);

        $panelY += 35;
        $text2 = new Text($dbEntity->uid.'_text_row_2');
        $text2->setFontSize(22);
        $text2->setOrigin($panelX, $panelY);
        $text2->setText("I: " . $dbEntity->tile_i . ' - J: ' . $dbEntity->tile_j);
        $text2->setRenderable(false);

        //Buttons
        $sizeButton = $size * 0.7;
        $colorButton = 0x0000FF;
        $colorString = 0xFFFFFF;

        $player_id = $this->dbEntity->specie->player_id;

        //WS Port

        $jsMovPaths = [];
        $directions = ['up', 'left', 'down', 'right'];
        foreach ($directions as $direction) {

            $jsPathMov = resource_path('js/function/entity/movement_ws.blade.php');
            $jsContentMov = file_get_contents($jsPathMov);
            $jsContentMov = str_replace('__gateway_base__', $gatewayBaseUrl, $jsContentMov);
            $jsContentMov = Helper::setCommonJsCode($jsContentMov, Str::random(20));

            $jsContentMov = str_replace('__port__', $wsPort, $jsContentMov);
            $jsContentMov = str_replace('__action__', $direction, $jsContentMov);
            $jsContentMov = str_replace('__ENTITY_UID__', (string) $dbEntity->uid, $jsContentMov);
            $jsContentMov = str_replace('__MAP_DETAIL_ID__', (string) ($this->dbEntity->map_detail_id ?? 0), $jsContentMov);

            $jsMovPaths[$direction] = $jsContentMov;

        }

        // Movement row
        $panelY += 50;
        $movementButtonsStartX = $panelX;
        $upButton = new ButtonDraw($dbEntity->uid.'_button_up');
        $upButton->setSize($sizeButton, $sizeButton);
        $upButton->setOrigin($panelX, $panelY);
        $upButton->setString('↑');
        $upButton->setColorButton($colorButton);
        $upButton->setColorString($colorString);
        $upButton->setTextFontSize(22);
        $upButton->setOnClick($jsMovPaths['up']);
        $upButton->setRenderable(false);
        $upButton->build();

        //Left
        $panelX += $sizeButton * 1.2;
        $leftButton = new ButtonDraw($dbEntity->uid.'_button_left');
        $leftButton->setSize($sizeButton, $sizeButton);
        $leftButton->setOrigin($panelX, $panelY);
        $leftButton->setString('←');
        $leftButton->setColorButton($colorButton);
        $leftButton->setColorString($colorString);
        $leftButton->setTextFontSize(22);
        $leftButton->setOnClick($jsMovPaths['left']);
        $leftButton->setRenderable(false);
        $leftButton->build();

        //Down
        $panelX += $sizeButton * 1.2;
        $downButton = new ButtonDraw($dbEntity->uid.'_button_down');
        $downButton->setSize($sizeButton, $sizeButton);
        $downButton->setOrigin($panelX, $panelY);
        $downButton->setString('↓');
        $downButton->setColorButton($colorButton);
        $downButton->setColorString($colorString);
        $downButton->setTextFontSize(22);
        $downButton->setOnClick($jsMovPaths['down']);
        $downButton->setRenderable(false);
        $downButton->build();

        //Right
        $panelX += $sizeButton * 1.2;
        $rightButton = new ButtonDraw($dbEntity->uid.'_button_right');
        $rightButton->setSize($sizeButton, $sizeButton);
        $rightButton->setOrigin($panelX, $panelY);
        $rightButton->setString('→');
        $rightButton->setColorButton($colorButton);
        $rightButton->setColorString($colorString);
        $rightButton->setTextFontSize(22);
        $rightButton->setOnClick($jsMovPaths['right']);
        $rightButton->setRenderable(false);
        $rightButton->build();

        // Division button (sempre disegnato, visibilità gestita da polling PlayerValue)
        $divisionButton = null;
        $divisionButtonY = $panelY + $sizeButton + 15;

        $jsPathDivision = resource_path('js/function/entity/click_division.blade.php');
        $jsContentDivision = file_get_contents($jsPathDivision);
        $jsContentDivision = str_replace('__gateway_base__', $gatewayBaseUrl, $jsContentDivision);
        $jsContentDivision = Helper::setCommonJsCode($jsContentDivision, Str::random(20));
        $jsContentDivision = str_replace('__port__', $wsPort, $jsContentDivision);
        $jsContentDivision = str_replace('__PLAYER_ID__', (string) $player_id, $jsContentDivision);

        $divisionButton = new ButtonDraw($dbEntity->uid.'_button_division');
        $divisionButton->setSize(220, 40);
        $divisionButton->setOrigin($movementButtonsStartX, $divisionButtonY);
        $divisionButton->setString('Divisione');
        $divisionButton->setColorButton(0x0000FF);
        $divisionButton->setColorString($colorString);
        $divisionButton->setTextFontSize(20);
        $divisionButton->setOnClick($jsContentDivision);
        $divisionButton->setRenderable(false);
        $divisionButton->build();

        // Evolution button (sempre disegnato, visibilità e blocco gestiti da polling PlayerValue)
        $evolutionButton = null;

        $jsPathEvolution = resource_path('js/function/entity/click_evolution.blade.php');
        $jsContentEvolution = file_get_contents($jsPathEvolution);
        $jsContentEvolution = Helper::setCommonJsCode($jsContentEvolution, Str::random(20));

        $evolutionButtonY = $divisionButtonY + 40 + 15;
        $evolutionButton = new ButtonDraw($dbEntity->uid.'_button_evolution');
        $evolutionButton->setSize(220, 40);
        $evolutionButton->setOrigin($movementButtonsStartX, $evolutionButtonY);
        $evolutionButton->setString('Evoluzione');
        $evolutionButton->setColorButton(0x800080);
        $evolutionButton->setColorString($colorString);
        $evolutionButton->setTextFontSize(20);
        $evolutionButton->setOnClick($jsContentEvolution);
        $evolutionButton->setRenderable(false);
        $evolutionButton->build();

        //Progress Bar
        $itemBars = [];

        $genomeIds = $dbEntity->genomes->pluck('id')->toArray();
        $entityInformations = EntityInformation::query()
            ->whereIn('genome_id', $genomeIds)
            ->with(['genome'])
            ->get();

        $panelX = $centerSquare['x'] + ($size / 3) + 10;
        // Calculate extra spacing based on which division/evolution buttons are visible
        $extraButtonSpacing = 0;
        if ($divisionButton !== null) {
            $extraButtonSpacing += 55; // division button height + gap
        }
        if ($evolutionButton !== null) {
            $extraButtonSpacing += 55; // evolution button height + gap
        }
        $panelY += $sizeButton + 55 + $extraButtonSpacing;

        $genomeIds = $dbEntity->genomes->pluck('id')->toArray();
        $entityInformations = EntityInformation::query()
            ->whereIn('genome_id', $genomeIds)
            ->with(['genome'])
            ->get();

        foreach($entityInformations as $entityInformation) {
            $genome = $entityInformation->genome;
            $gene = $genome->gene;
            if($gene->type === 'dynamic_max') {
               
                $progressBar = new BarGeneDraw($dbEntity->uid.'_progress_bar_'.$gene->key, $gene);
                if ($gene->image_url) {
                    $progressBar->setImagePath($gene->image_url);
                }
                $progressBar->setName($gene->name);
                $progressBar->setMin($genome->min);
                $progressBar->setMax($genome->max);
                $progressBar->setValue($entityInformation->value);
                $progressBar->setModifier($genome->modifier);
                $progressBar->setBorderColor(Colors::LIGHT_GRAY);
                $progressBar->setBarColor(Colors::RED);
                $progressBar->setOrigin($panelX, $panelY);
                $progressBar->setSize(380, 20);
                $progressBar->setRenderable(false);
                $progressBar->build();

                $itemBars[] = $progressBar->getDrawItems();
                $panelY += 80;

            }
        }

        $chimicalElements = $dbEntity->chimicalElements()->with(['playerRuleChimicalElement.details.effects.gene'])->get();
        
        foreach($chimicalElements as $entityChimicalElement) {
            $barChimicalElement = new BarChimicalElementDraw($entityChimicalElement);
            $rule = $entityChimicalElement->playerRuleChimicalElement;
            $complexId = $rule->complex_chimical_element_id ?? null;
            if ($complexId && file_exists(public_path('storage/complex_chimical_elements/' . $complexId . '.png'))) {
                $barChimicalElement->setImagePath('/storage/complex_chimical_elements/' . $complexId . '.png');
            } elseif (($rule->chimical_element_id ?? null) && file_exists(public_path('storage/chimical_elements/' . $rule->chimical_element_id . '.png'))) {
                $barChimicalElement->setImagePath('/storage/chimical_elements/' . $rule->chimical_element_id . '.png');
            }
            $barChimicalElement->setWidth(380);
            $barChimicalElement->setOrigin($panelX, $panelY);
            $barChimicalElement->setRenderable(false);
            $barChimicalElement->build();

            $itemBars[] = $barChimicalElement->getDrawItems();
            $panelY += 80;
        }

        //Close button (dark grey button with a white X) in the top-right corner of the panel
        $closeButtonSize = 28;
        $closeButtonMargin = 6;
        $panelJson = $panel->buildJson();
        $closeButtonX = $panel->getOriginX() + ($panelJson['width'] ?? 400) - $closeButtonSize - $closeButtonMargin;
        $closeButtonY = $panel->getOriginY() + $closeButtonMargin;

        $jsPathClosePanel = resource_path('js/function/entity/click_close_entity_panel.blade.php');
        $jsContentClosePanel = file_get_contents($jsPathClosePanel);
        $jsContentClosePanel = str_replace('__PANEL_UID__', $dbEntity->uid . '_panel', $jsContentClosePanel);
        $jsContentClosePanel = Helper::setCommonJsCode($jsContentClosePanel, Str::random(20));

        $closePanelButton = new Rectangle($dbEntity->uid . '_panel_close_button');
        $closePanelButton->setOrigin($closeButtonX, $closeButtonY);
        $closePanelButton->setSize($closeButtonSize, $closeButtonSize);
        $closePanelButton->setColor(Colors::DARK_GRAY);
        $closePanelButton->setBorderRadius(6);
        $closePanelButton->setRenderable(false);
        $closePanelButton->addAttributes('z_index', 10060);
        $closePanelButton->setInteractive(BasicDraw::INTERACTIVE_POINTER_DOWN, $jsContentClosePanel);

        $closePanelText = new Text($dbEntity->uid . '_panel_close_text');
        $closePanelText->setCenterAnchor(true);
        $closePanelText->setOrigin(
            $closeButtonX + (int) floor($closeButtonSize / 2),
            $closeButtonY + (int) floor($closeButtonSize / 2)
        );
        $closePanelText->setText('X');
        $closePanelText->setFontSize(18);
        $closePanelText->setColor(Colors::WHITE);
        $closePanelText->setRenderable(false);
        $closePanelText->addAttributes('z_index', 10061);
        $closePanelText->setInteractive(BasicDraw::INTERACTIVE_POINTER_DOWN, $jsContentClosePanel);

        //Set Children (Panel)
        $entityImage->addChild($panel);
        $panel->addChild($text1);
        $panel->addChild($text2);
        foreach ($upButton->getDrawItems() as $item) {$panel->addChild($item);}
        foreach ($leftButton->getDrawItems() as $item) {$panel->addChild($item);}
        foreach ($downButton->getDrawItems() as $item) {$panel->addChild($item);}
        foreach ($rightButton->getDrawItems() as $item) {$panel->addChild($item);}
        if ($divisionButton !== null) {
            foreach ($divisionButton->getDrawItems() as $item) {$panel->addChild($item);}
        }
        if ($evolutionButton !== null) {
            foreach ($evolutionButton->getDrawItems() as $item) {$panel->addChild($item);}
        }
        foreach ($itemBars as $items) {
            foreach ($items as $item) {
                if (is_object($item)) {
                    $panel->addChild($item);
                }
            }
        }
        $panel->addChild($closePanelButton);
        $panel->addChild($closePanelText);

        //Get JSON
        $this->drawItems[] = $entityImage->buildJson();
        $this->drawItems[] = $positionTile->buildJson();
        $this->drawItems[] = $panel->buildJson();
        $this->drawItems[] = $text1->buildJson();
        $this->drawItems[] = $text2->buildJson();
        $this->drawItems[] = $closePanelButton->buildJson();
        $this->drawItems[] = $closePanelText->buildJson();
        foreach ($upButton->getDrawItems() as $item) {$this->drawItems[] = $item->buildJson();}
        foreach ($leftButton->getDrawItems() as $item) {$this->drawItems[] = $item->buildJson();}
        foreach ($downButton->getDrawItems() as $item) {$this->drawItems[] = $item->buildJson();}
        foreach ($rightButton->getDrawItems() as $item) {$this->drawItems[] = $item->buildJson();}
        if ($divisionButton !== null) {
            foreach ($divisionButton->getDrawItems() as $item) {$this->drawItems[] = $item->buildJson();}
        }
        if ($evolutionButton !== null) {
            foreach ($evolutionButton->getDrawItems() as $item) {$this->drawItems[] = $item->buildJson();}
        }

        // EntityEvolutionDraw: modal per modificare i colori delle zone
        $evolutionDraw = new EntityEvolutionDraw($dbEntity);
        $evolutionDraw->build();
        foreach ($evolutionDraw->getDrawItems() as $item) {
            $this->drawItems[] = $item->buildJson();
        }
        // Inietta initJs nell'evoluzione button
        if ($evolutionButton !== null && $evolutionDraw->getInitJs() !== '') {
            $jsWithInit = $evolutionDraw->getInitJs() . "\n" . $jsContentEvolution;
            foreach ($this->drawItems as &$di) {
                $uid = $di['uid'] ?? '';
                if ($uid === ($dbEntity->uid . '_button_evolution_rect') || $uid === ($dbEntity->uid . '_button_evolution_text')) {
                    if (isset($di['attributes']['interactives']['items']['pointerdown'])) {
                        $newJs = Helper::setCommonJsCode($jsWithInit, Str::random(20));
                        $di['attributes']['interactives']['items']['pointerdown'] = $newJs;
                    }
                }
            }
            unset($di);
        }

        foreach ($itemBars as $items) {
            foreach ($items as $item) {
                if (is_object($item)) {
                    $this->drawItems[] = $item->buildJson();
                }
            }
        }

        $this->drawItems = ScrollGroup::attachMany($this->drawItems, Helper::MAP_SCROLL_GROUP_MAIN);
        $this->attachUidCollectionAttribute((string) $dbEntity->uid);

    }

    private function attachUidCollectionAttribute(string $rootUid): void
    {
        $uids = [];
        foreach ($this->drawItems as $drawItem) {
            $uid = $drawItem['uid'] ?? null;
            if (is_string($uid) && $uid !== '') {
                $uids[] = $uid;
            }
        }
        $uids = array_values(array_unique($uids));
        if (!in_array($rootUid, $uids, true)) {
            array_unshift($uids, $rootUid);
        }

        foreach ($this->drawItems as &$drawItem) {
            if (($drawItem['uid'] ?? null) !== $rootUid) {
                continue;
            }
            if (!isset($drawItem['attributes']) || !is_array($drawItem['attributes'])) {
                $drawItem['attributes'] = [];
            }
            $drawItem['attributes']['uids'] = $uids;
            break;
        }
        unset($drawItem);
    }

}
