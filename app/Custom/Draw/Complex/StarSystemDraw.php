<?php

namespace App\Custom\Draw\Complex;

use App\Custom\Draw\Primitive\BasicDraw;
use App\Custom\Draw\Primitive\Circle;
use App\Custom\Draw\Primitive\Rectangle;
use App\Custom\Draw\Primitive\Text;
use App\Helper\Helper;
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
    private int $centerX;
    private int $centerY;
    private float $scale = 0;
    private int $maxRadius = 230;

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

        // Pannello dello stesso colore del viewport modal (0xF4F4F4):
        // resta come container per i figli ma e' visivamente invisibile
        $panel = new Rectangle($this->uid . '_panel');
        $panel->setOrigin(0, 0);
        $panel->setSize($this->width, $this->height);
        $panel->setColor(0xF4F4F4);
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
            $planets = $zone->zonePlanets;
            $count = $planets->count();
            foreach ($planets as $i => $zp) {
                $orbitR = (int) round(((int) $zp->radius) * $this->scale);
                // Clamp: i pianeti restano dentro il pannello
                $orbitR = min($orbitR, $this->maxRadius - 12);
                if ($orbitR <= 0) {
                    continue;
                }
                $phase = (M_PI * 2 * $i / max(1, $count)) + ((int) $zone->id * 0.7);
                $speed = 0.25 + ($planetIndex % 3) * 0.12;

                $px = $this->centerX + $orbitR * cos($phase);
                $py = $this->centerY + $orbitR * sin($phase);

                $planet = new Circle($this->uid . '_planet_' . $planetIndex);
                $planet->setOrigin((int) round($px), (int) round($py));
                $planet->setRadius(6);
                $planet->setColor(self::PLANET_COLORS[$planetIndex % count(self::PLANET_COLORS)]);
                $planet->addAttributes('z_index', 20045);
                $planet->addAttributes('detail_group', 'sl_detail');
                $children[] = $planet;

                $this->planetConfigs[] = [
                    'uid' => $planet->getUid(),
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
