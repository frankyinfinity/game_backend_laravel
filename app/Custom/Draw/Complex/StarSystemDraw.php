<?php

namespace App\Custom\Draw\Complex;

use App\Custom\Draw\Primitive\BasicDraw;
use App\Custom\Draw\Primitive\Circle;
use App\Custom\Draw\Primitive\Rectangle;
use App\Custom\Draw\Primitive\Text;
use App\Helper\Helper;
use App\Models\Planet;
use App\Models\Star;

/**
 * Sistema stellare per la SelectLocationDraw: stella al centro, zone come
 * cerchi concentrici (alpha) e pianeti che orbitano (animazione via JS).
 *
 * Il pannello è un Rectangle contenitore: tutti gli elementi sono children
 * con coordinate relative al pannello (posizione 0,0).
 */
class StarSystemDraw
{
    private string $uid;
    private int $width = 520;
    private int $height = 480;
    private array $drawItems = [];
    private array $planetConfigs = [];
    private array $orbitRadii = [];
    private int $centerX;
    private int $centerY;
    private float $scale = 0;
    private int $maxRadius = 180;
    private int $selectedPlanetId = 0;

    private const PLANET_COLORS = [
        0x58A6FF, 0xFF8A65, 0xBA68C8, 0x4DD0E1,
        0xFFD54F, 0xA1887F, 0x81C784,
    ];

    public function __construct(string $uid)
    {
        $this->uid = $uid;
        $this->centerX = (int) ($this->width / 2);
        $this->centerY = (int) ($this->height / 2) - 10;
    }

    public function getUid(): string
    {
        return $this->uid;
    }

    public function setSelectedPlanetId(int $planetId): void
    {
        $this->selectedPlanetId = $planetId;
    }

    public function setSize(int $width, int $height): void
    {
        $this->width = $width;
        $this->height = $height;
        $this->centerX = (int) ($width / 2);
        $this->centerY = (int) ($height / 2) - 10;
    }

    /**
     * Costruisce il pannello + figli. Ritorna il pannello (con children).
     */
    public function build(Star $star): Rectangle
    {
        $zones = $star->zones()->with('zonePlanets.planet')->get();

        // Scala: raggio massimo = max(zone.to)
        $maxTo = 0;
        foreach ($zones as $z) {
            if ((int) $z->to > $maxTo) {
                $maxTo = (int) $z->to;
            }
        }
        $this->scale = $maxTo > 0 ? $this->maxRadius / $maxTo : 0;

        // Pannello grigio leggermente piu' scuro del viewport modal (0xF4F4F4):
        // resta come container per i figli
        $panel = new Rectangle($this->uid . '_panel');
        $panel->setOrigin(0, 0);
        $panel->setSize($this->width, $this->height);
        $panel->setColor(0xD8D8D8);
        $panel->addAttributes('z_index', 20040);
        $panel->addAttributes('detail_group', 'sl_detail');

        $children = [];

        // Zone: cerchi pieni alpha, dal più esterno al più interno
        $sortedZones = $zones->sortByDesc('to')->values();
        foreach ($sortedZones as $zone) {
            $zoneRadius = (int) round(((int) $zone->to) * $this->scale);
            if ($zoneRadius <= 0) {
                continue;
            }
            $zoneCircle = new Circle($this->uid . '_zone_' . $zone->id);
            $zoneCircle->setOrigin($this->centerX, $this->centerY);
            $zoneCircle->setRadius($zoneRadius);
            $zoneCircle->setColor($this->rgbToInt($zone->rgb));
            $zoneCircle->addAttributes('alpha', 0.35);
            $zoneCircle->addAttributes('z_index', 20041);
            $zoneCircle->addAttributes('detail_group', 'sl_detail');
            $children[] = $zoneCircle;
        }

        // Label zone (sotto l'anello, al centro)
        $labelZones = $zones->sortBy('to')->values();
        foreach ($labelZones as $zone) {
            $labelY = $this->centerY + (int) round(((int) $zone->to) * $this->scale) + 12;
            $label = new Text($this->uid . '_zonelabel_' . $zone->id);
            $label->setCenterAnchor(true);
            $label->setOrigin($this->centerX, $labelY);
            $label->setText((string) $zone->name);
            $label->setColor(0x555555);
            $label->setFontSize(10);
            $label->setFontFamily(Helper::DEFAULT_FONT_FAMILY);
            $label->addAttributes('z_index', 20046);
            $label->addAttributes('detail_group', 'sl_detail');
            $children[] = $label;
        }

        // Pianeti in orbita (posizione iniziale distribuita)
        $planetIndex = 0;
        foreach ($zones->sortBy('from') as $zone) {
            // Solo pianeti completati (stato finale)
            $planets = $zone->zonePlanets
                ->filter(fn($zp) => (int) ($zp->planet->state ?? 0) === Planet::STATE_COMPLETED)
                ->values();
            $count = $planets->count();
            foreach ($planets as $i => $zp) {
                $orbitR = (int) round(((int) $zp->radius) * $this->scale);
                // Clamp: i pianeti restano dentro il pannello
                $orbitR = min($orbitR, $this->maxRadius - 12);
                if ($orbitR <= 0) {
                    continue;
                }
                $this->orbitRadii[$orbitR] = true;
                $phase = (M_PI * 2 * $i / max(1, $count)) + ((int) $zone->id * 0.7);
                $speed = 0.3 + ($planetIndex % 3) * 0.15;

                $px = $this->centerX + $orbitR * cos($phase);
                $py = $this->centerY + $orbitR * sin($phase);

                $planet = new Circle($this->uid . '_planet_' . $planetIndex);
                $planet->setOrigin((int) round($px), (int) round($py));
                $planet->setRadius(8);
                // Colore dal campo rgb del pianeta (fallback palette)
                $planetColor = !empty($zp->planet->rgb)
                    ? $this->rgbToInt($zp->planet->rgb)
                    : self::PLANET_COLORS[((int) $zp->planet_id) % count(self::PLANET_COLORS)];
                $planet->setColor($planetColor);
                $planet->addAttributes('z_index', 20045);
                $planet->addAttributes('detail_group', 'sl_detail');
                $planet->addAttributes('cell_data', json_encode([
                    'planet_id' => (int) $zp->planet_id,
                    'star_id' => (int) $star->id,
                ]));
                $children[] = $planet;

                // Nome pianeta: segue il pianeta via animazione JS
                $pname = new Text($this->uid . '_pname_' . $planetIndex);
                $pname->setOrigin((int) round($px) + 10, (int) round($py) - 8);
                $pname->setText((string) ($zp->planet->name ?? ''));
                $pname->setColor(0x333333);
                $pname->setFontSize(11);
                $pname->setFontFamily(Helper::DEFAULT_FONT_FAMILY);
                $pname->addAttributes('z_index', 20046);
                $pname->addAttributes('detail_group', 'sl_detail');
                $children[] = $pname;

                $this->planetConfigs[] = [
                    'uid' => $planet->getUid(),
                    'labelUid' => $pname->getUid(),
                    'planet_id' => (int) $zp->planet_id,
                    'selected' => ((int) $zp->planet_id === $this->selectedPlanetId),
                    'orbitR' => $orbitR,
                    'speed' => $speed,
                    'phase' => $phase,
                ];
                $planetIndex++;
            }
        }

        // Stella al centro
        $starCircle = new Circle($this->uid . '_star');
        $starCircle->setOrigin($this->centerX, $this->centerY);
        $starCircle->setRadius(22);
        $starCircle->setColor($this->rgbToInt($star->rgb));
        $starCircle->addAttributes('z_index', 20047);
        $starCircle->addAttributes('detail_group', 'sl_detail');
        $children[] = $starCircle;

        // Nome stella sotto il centro
        $starName = new Text($this->uid . '_starname');
        $starName->setCenterAnchor(true);
        $starName->setOrigin($this->centerX, $this->centerY + 34);
        $starName->setText((string) $star->name);
        $starName->setColor(0x222222);
        $starName->setFontSize(13);
        $starName->setFontFamily(Helper::DEFAULT_FONT_FAMILY);
        $starName->addAttributes('z_index', 20048);
        $starName->addAttributes('detail_group', 'sl_detail');
        $children[] = $starName;

        // Registra children sul pannello (relative = coords, padre a 0,0)
        foreach ($children as $child) {
            $panel->addChild($child);
            $this->drawItems[] = $child;
        }

        return $panel;
    }

    public function getDrawItems(): array
    {
        return $this->drawItems;
    }

    public function getPlanetConfigs(): array
    {
        return $this->planetConfigs;
    }

    /**
     * Raggi orbita univoci (per disegnare i cerchi di orbita).
     */
    public function getOrbitRadii(): array
    {
        return array_keys($this->orbitRadii);
    }

    public function getCenter(): array
    {
        return ['x' => $this->centerX, 'y' => $this->centerY];
    }

    private function rgbToInt($rgb): int
    {
        $parts = array_map('intval', explode(',', (string) $rgb));
        if (count($parts) !== 3) {
            return 0xF4B400;
        }
        return ($parts[0] << 16) | ($parts[1] << 8) | $parts[2];
    }
}
