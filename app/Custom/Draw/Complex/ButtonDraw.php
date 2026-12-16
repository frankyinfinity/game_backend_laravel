<?php

namespace App\Custom\Draw\Complex;
use App\Custom\Draw\Primitive;
use App\Custom\Draw\Primitive\BasicDraw;
use App\Custom\Draw\Primitive\Text;
use App\Helper\Helper;

class ButtonDraw {

    private $uid;
    public function __construct($uid) {
        $this->uid = $uid;
        $this->textFontFamily = Helper::DEFAULT_FONT_FAMILY;
        $this->textFontSize = Helper::DEFAULT_FONT_SIZE;
        $this->renderable = true;
    }

    private array $drawItems = [];
    public function getDrawItems(): array
    {
        return $this->drawItems;
    } 

    private $width;
    private $height;
    private $x;
    private $y;
    private $string;
    private $colorButton;
    private $colorString;
    private string $textFontFamily;
    private int $textFontSize;
    private $onClickFunction;
    private $borderRadius = 0;

    public function setSize($width, $height): void
    {
        $this->width = $width;
        $this->height = $height;
    }

    public function setBorderRadius($radius): void
    {
        $this->borderRadius = $radius;
    }

    public function setOrigin($x, $y): void
    {
        $this->x = $x;
        $this->y = $y;
    }

    public function setString($string): void
    {
        $this->string = $string;
    }

    public function setColorButton($color): void
    {
        $this->colorButton = $color;
    }

    public function setColorString($color): void
    {
        $this->colorString = $color;
    }

    public function setTextFontSize(int $value): void
    {
        $this->textFontSize = $value;
    }

    public function setTextFontFamily(string $value): void
    {
        $this->textFontFamily = $value;
    }

    public function setOnClick($onClickFunction): void
    {
        $this->onClickFunction = $onClickFunction;
    }

    private $renderable;
    public function setRenderable($renderable) {
        $this->renderable = $renderable;
    }

    

    public function build() {

        $uid = $this->uid;
        $width = $this->width;
        $height = $this->height;
        $x = $this->x;
        $y = $this->y;
        $string = $this->string;
        $colorButton = $this->colorButton;
        $colorString = $this->colorString;

        //Rect
        $rect = new Primitive\Rectangle($uid.'_rect');
        $rect->setSize($width, $height);
        $rect->setOrigin($x, $y);
        $rect->setColor($colorButton);
        $rect->setBorderRadius($this->borderRadius);
        $rect->setRenderable($this->renderable);

        if($this->onClickFunction !== null) {
            $onClickFunction = $this->onClickFunction;
            $rect->setInteractive(BasicDraw::INTERACTIVE_POINTER_DOWN, $onClickFunction);
        }

        //Text
        $centerRect = $rect->getCenter();
        $x = $centerRect['x'];
        $y = $centerRect['y'];
        $fontFamily = $this->textFontFamily;
        $fontSize = $this->textFontSize;

        $text = new Text($uid.'_text');
        $text->setCenterAnchor(true);
        $text->setFontFamily($fontFamily);
        $text->setFontSize($fontSize);
        $text->setOrigin($x, $y);
        $text->setText($string);
        $text->setColor($colorString);
        $text->setRenderable($this->renderable);

        $this->drawItems[] = $rect;
        $this->drawItems[] = $text;

    }

}