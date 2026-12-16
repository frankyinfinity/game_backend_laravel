<?php

namespace App\Custom\Draw\Complex;

use App\Helper\Helper;
use App\Custom\Draw\Complex\Form\InputDraw;
use Illuminate\Support\Str;

/**
 * Pulsante che apre una ModalDraw vuota con titolo "Locazione".
 * Il contenuto della modal viene sempre svuotato (clearContentOnClose),
 * quindi ad ogni click del pulsante la modal si apre pulita.
 */
class SelectLocationDraw
{
    private string $uid;
    private ?int $playerId;
    private array $drawItems = [];

    // Button
    private int $x = 0;
    private int $y = 0;
    private int $width = 160;
    private int $height = 40;
    private string $title = 'Locazione';
    private int $buttonColor = 0x3b82f6;
    private int $textColor = 0xffffff;
    private int $textFontSize = 16;
    private int $buttonBorderRadius = 0;

    // Modal
    private int $screenWidth = 1280;
    private int $screenHeight = 720;
    private int $modalWidth = 600;
    private int $modalHeight = 400;
    private ?int $modalX = null;
    private ?int $modalY = null;
    private bool $modalScrollable = false;

    public function __construct(string $uid, ?int $playerId = null)
    {
        $this->uid = $uid;
        $this->playerId = $playerId;
    }

    public function getUid(): string
    {
        return $this->uid;
    }

    public function getModalUid(): string
    {
        return $this->uid . '_modal';
    }

    public function setPlayerId(int $playerId): void
    {
        $this->playerId = $playerId;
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

    public function setModalSize(int $width, int $height): void
    {
        $this->modalWidth = $width;
        $this->modalHeight = $height;
    }

    /**
     * Posizione fissa della modal (vicino al pulsante). Se impostata,
     * lo script di apertura non ricentra la modal sullo schermo.
     */
    public function setModalOrigin(int $x, int $y): void
    {
        $this->modalX = $x;
        $this->modalY = $y;
    }

    /**
     * Se il contenuto della modal puo' essere scrollato (default: false).
     */
    public function setModalScrollable(bool $scrollable): void
    {
        $this->modalScrollable = $scrollable;
    }

    public function setScreenSize(int $width, int $height): void
    {
        $this->screenWidth = $width;
        $this->screenHeight = $height;
    }

    public function setTitle(string $title): void
    {
        $this->title = $title;
    }

    public function setButtonColor(int $color): void
    {
        $this->buttonColor = $color;
    }

    public function setButtonBorderRadius(int $radius): void
    {
        $this->buttonBorderRadius = $radius;
    }

    public function getDrawItems(): array
    {
        return $this->drawItems;
    }

    public function build(): void
    {
        $this->drawItems = [];

        // ModalDraw vuota: nessun content item, svuotata ad ogni chiusura
        $modal = new ModalDraw($this->getModalUid(), $this->playerId);
        $modal->setTitle($this->title);
        $modal->setScreenSize($this->screenWidth, $this->screenHeight);
        $modal->setSize($this->modalWidth, $this->modalHeight);
        // Default: la modal appare subito sotto il pulsante (piccolo margine)
        $modalX = $this->modalX ?? $this->x;
        $modalY = $this->modalY ?? ($this->y + $this->height + 8);
        $modal->setOrigin($modalX, $modalY);
        $modal->setRenderable(false); // Nascosta fino al click
        $modal->setClearContentOnClose(true); // Svuota il contenuto: ad ogni apertura e' pulita
        $modal->setScrollable($this->modalScrollable); // Contenuto non scrollabile (default)
        $modal->build();

        // Pulsante che apre la modal
        $button = new ButtonDraw($this->uid . '_button');
        $button->setOrigin($this->x, $this->y);
        $button->setSize($this->width, $this->height);
        $button->setString($this->title);
        $button->setColorButton($this->buttonColor);
        $button->setColorString($this->textColor);
        $button->setTextFontSize($this->textFontSize);
        $button->setTextFontFamily(Helper::DEFAULT_FONT_FAMILY);
        $button->setBorderRadius($this->buttonBorderRadius);

        $jsOpenModal = file_get_contents(resource_path('js/function/modal/click_open_location_modal.blade.php'));
        $jsOpenModal = str_replace('__MODAL_UID__', $this->getModalUid(), $jsOpenModal);

        // Renderer condiviso per gli item della modal (pseudo-include, come SidebarDraw)
        $jsAddElementsToModal = file_get_contents(resource_path('js/function/modal/add_elements_to_modal.blade.php'));
        $jsOpenModal = str_replace('// __INCLUDE_ADD_ELEMENTS_TO_MODAL__', $jsAddElementsToModal, $jsOpenModal);

        // Funzione di restore (riporta Locazione allo stato iniziale): la definiamo
        // una volta appendendola al js di apertura modal (eseguito al primo click).
        $jsCancelFn = file_get_contents(resource_path('js/function/modal/location_confirm_cancel.blade.php'));
        $jsOpenModal .= "\n" . $jsCancelFn;
        $jsOpenModal = Helper::setCommonJsCode($jsOpenModal, Str::random(20));
        $button->setOnClick($jsOpenModal);
        $button->build();

        // InputDraw sotto il pulsante: mostra il JSON della selezione confermata
        $inputUid = $this->uid . '_input';
        $input = new InputDraw($inputUid, '');
        $input->setName('location_json');
        $input->setRequired(false);
        $input->setTitle('');
        $input->setOrigin($this->x, $this->y + $this->height + 12);
        $input->setSize(500, 44);
        $input->setBackgroundColor(0xFFFFFF);
        $input->setBorderColor(0xCBD5E1);
        $input->setBorderThickness(1);
        $input->setBoxIconColor(0xE2E8F0);
        $input->setBoxIconTextColor(0x64748B);
        $input->setValueColor(0x111827);
        $input->setValue('');
        $input->build();

        // Pulsante "Annulla" rosso a destra del pulsante Locazione (nascosto finche' non serve)
        $cancelUid = $this->uid . '_cancel_button';
        $cancel = new ButtonDraw($cancelUid);
        $cancel->setOrigin($this->x + $this->width + 12, $this->y);
        $cancel->setSize(110, $this->height);
        $cancel->setString('Annulla');
        $cancel->setColorButton(0xDC2626);
        $cancel->setColorString(0xFFFFFF);
        $cancel->setTextFontSize($this->textFontSize);
        $cancel->setTextFontFamily(Helper::DEFAULT_FONT_FAMILY);
        $cancel->setRenderable(false); // visibile solo dopo una conferma
        $jsCancel = "window.__locationConfirmCancel && window.__locationConfirmCancel();";
        $cancel->setOnClick($jsCancel);
        $cancel->build();

        // InputDraw restituisce array gia' buildJson(): li wrappa in oggetti
        // con buildJson() per uniformare con modal/button/cancel (oggetti BasicDraw).
        $inputItems = array_map(function (array $arr) {
            // Input nascosto: resta nel draw per il form, ma non e' visibile
            if (isset($arr['attributes']) && is_array($arr['attributes'])) {
                $arr['attributes']['renderable'] = false;
            }
            return new class($arr) {
                private array $arr;
                public function __construct(array $arr) { $this->arr = $arr; }
                public function buildJson(): array { return $this->arr; }
            };
        }, $input->getDrawItems());

        $this->drawItems = array_merge($modal->getDrawItems(), $button->getDrawItems(), $inputItems, $cancel->getDrawItems());
    }
}
