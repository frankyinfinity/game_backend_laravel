<?php

namespace App\Custom\Draw\Complex;

use App\Custom\Draw\Primitive\BasicDraw;
use App\Custom\Draw\Primitive\Rectangle;
use App\Helper\Helper;
use Illuminate\Support\Str;

/**
 * Viewport quadrato/rettangolare con scroll drag&drop (stesso meccanismo
 * della content viewport di ModalDraw: riusa drag_scroll_modal.blade.php).
 *
 * I figli vanno aggiunti con addChild() gia' posizionati in coordinate
 * assolute: la classe calcola i bounds del contenuto e abilita il drag.
 */
class ScrollViewportDraw
{
    private string $uid;
    private int $x = 0;
    private int $y = 0;
    private int $width = 400;
    private int $height = 400;
    private int $color = 0xF8FAFC;
    private ?int $borderColor = 0xCBD5E1;
    private int $borderWidth = 1;
    private int $borderRadius = 8;
    private int $baseZIndex = 20005;
    private array $children = [];
    private array $drawItems = [];
    private array $extraAttributes = [];

    public function __construct(string $uid)
    {
        $this->uid = $uid;
    }

    public function getUid(): string
    {
        return $this->uid;
    }

    public function setOrigin(int $x, int $y): void
    {
        $this->x = $x;
        $this->y = $y;
    }

    public function setSize(int $width, int $height): void
    {
        $this->width = $width;
        $this->height = $height;
    }

    public function setColor(int $color): void
    {
        $this->color = $color;
    }

    public function setBorderColor(?int $color): void
    {
        $this->borderColor = $color;
    }

    public function setBorderWidth(int $width): void
    {
        $this->borderWidth = $width;
    }

    public function setBorderRadius(int $radius): void
    {
        $this->borderRadius = $radius;
    }

    public function setBaseZIndex(int $zIndex): void
    {
        $this->baseZIndex = $zIndex;
    }

    public function setExtraAttribute(string $key, $value): void
    {
        $this->extraAttributes[$key] = $value;
    }

    /**
     * Aggiunge un figlio gia' posizionato in coordinate assolute.
     */
    public function addChild(BasicDraw $draw): void
    {
        $this->children[] = $draw;
    }

    public function getDrawItems(): array
    {
        return $this->drawItems;
    }

    private function estimateSize(BasicDraw $draw): array
    {
        $json = $draw->buildJson();
        $width = isset($json['width']) && is_numeric($json['width']) ? (int) $json['width'] : 0;
        $height = isset($json['height']) && is_numeric($json['height']) ? (int) $json['height'] : 0;

        if (isset($json['points']) && is_array($json['points']) && count($json['points']) > 0) {
            $xs = array_map(static fn($p) => (int) ($p['x'] ?? 0), $json['points']);
            $ys = array_map(static fn($p) => (int) ($p['y'] ?? 0), $json['points']);
            $width = max($xs) - min($xs);
            $height = max($ys) - min($ys);
        }

        return [$width, $height];
    }

    public function build(): void
    {
        $this->drawItems = [];

        $viewport = new Rectangle($this->uid . '_content_viewport');
        $viewport->setOrigin($this->x, $this->y);
        $viewport->setSize($this->width, $this->height);
        $viewport->setColor($this->color);
        $viewport->setBorderColor($this->borderColor);
        $viewport->setBorderWidth($this->borderWidth);
        $viewport->setBorderRadius($this->borderRadius);
        $viewport->addAttributes('z_index', $this->baseZIndex);
        $this->drawItems[] = $viewport;

        $childUids = [];
        $basePositionsX = [];
        $basePositionsY = [];
        $itemWidths = [];
        $itemHeights = [];
        $basePoints = [];
        $initialRenderables = [];
        $contentLeft = null;
        $contentRight = null;
        $contentTop = null;
        $contentBottom = null;

        foreach ($this->children as $index => $draw) {
            $json = $draw->buildJson();
            $absoluteX = isset($json['x']) && is_numeric($json['x']) ? (int) $json['x'] : $this->x;
            $absoluteY = isset($json['y']) && is_numeric($json['y']) ? (int) $json['y'] : $this->y;
            $draw->setOrigin($absoluteX, $absoluteY);

            $originalRenderable = (bool) (($json['attributes']['renderable'] ?? true));
            $draw->setRenderable($originalRenderable);
            $draw->addAttributes('z_index', $this->baseZIndex + 15 + $index);

            [$width, $height] = $this->estimateSize($draw);

            $itemLeft = $absoluteX;
            $itemRight = $absoluteX + $width;
            $itemTop = $absoluteY;
            $itemBottom = $absoluteY + $height;

            $preview = $draw->buildJson();
            if (isset($preview['points']) && is_array($preview['points']) && count($preview['points']) > 0) {
                $xs = array_map(static fn($p) => (int) ($p['x'] ?? 0), $preview['points']);
                $ys = array_map(static fn($p) => (int) ($p['y'] ?? 0), $preview['points']);
                $itemLeft = min($xs);
                $itemRight = max($xs);
                $itemTop = min($ys);
                $itemBottom = max($ys);
                $basePoints[$draw->getUid()] = $preview['points'];
            }

            $contentLeft = $contentLeft === null ? $itemLeft : min($contentLeft, $itemLeft);
            $contentRight = $contentRight === null ? $itemRight : max($contentRight, $itemRight);
            $contentTop = $contentTop === null ? $itemTop : min($contentTop, $itemTop);
            $contentBottom = $contentBottom === null ? $itemBottom : max($contentBottom, $itemBottom);

            $childUids[] = $draw->getUid();
            $basePositionsX[$draw->getUid()] = $absoluteX;
            $basePositionsY[$draw->getUid()] = $absoluteY;
            $itemWidths[$draw->getUid()] = $width;
            $itemHeights[$draw->getUid()] = $height;
            $initialRenderables[$draw->getUid()] = $originalRenderable;

            // Niente addChild: i figli restano in coordinate assolute (lo scroll
            // li muove via shapes[uid].x/y); il reparenting PIXI romperebbe tutto.
            $this->drawItems[] = $draw;
        }

        $viewport->addAttributes('scroll_child_uids', $childUids);
        $viewport->addAttributes('scroll_base_positions_x', $basePositionsX);
        $viewport->addAttributes('scroll_base_positions_y', $basePositionsY);
        $viewport->addAttributes('scroll_item_widths', $itemWidths);
        $viewport->addAttributes('scroll_item_heights', $itemHeights);
        $viewport->addAttributes('scroll_base_points', $basePoints);
        $viewport->addAttributes('scroll_initial_renderables', $initialRenderables);
        $viewport->addAttributes('scroll_viewport_left', $this->x);
        $viewport->addAttributes('scroll_viewport_right', $this->x + $this->width);
        $viewport->addAttributes('scroll_viewport_top', $this->y);
        $viewport->addAttributes('scroll_viewport_bottom', $this->y + $this->height);
        $viewport->addAttributes('scroll_content_left', $contentLeft ?? $this->x);
        $viewport->addAttributes('scroll_content_right', $contentRight ?? $this->x);
        $viewport->addAttributes('scroll_content_top', $contentTop ?? $this->y);
        $viewport->addAttributes('scroll_content_bottom', $contentBottom ?? $this->y);
        $viewport->addAttributes('modal_uid', $this->uid);
        foreach ($this->extraAttributes as $key => $value) {
            $viewport->addAttributes($key, $value);
        }

        $jsDrag = file_get_contents(resource_path('js/function/modal/drag_scroll_viewport.blade.php'));
        $jsDrag = str_replace('__VIEWPORT_UID__', $this->uid . '_content_viewport', $jsDrag);
        $jsDrag = Helper::setCommonJsCode($jsDrag, Str::random(20));
        $viewport->setInteractive(BasicDraw::INTERACTIVE_POINTER_DOWN, $jsDrag);
    }
}
