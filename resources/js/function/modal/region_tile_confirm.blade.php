// Conferma finale selezione tile.
// Legge i dati da window.__tileMapSelected e window.__tileMapConfirmData
// (impostati da region_tile_click.blade.php) e:
//   1) chiude la modal Locazione
//   2) popola l'InputDraw con il JSON
//   3) rende il pulsante "Locazione" verde con simbolo e non cliccabile
//   4) mostra il pulsante "Annulla" rosso a destra (ripristina tutto)
window.__tileMapConfirmFinal = function () {
    var sel = window.__tileMapSelected;
    var data = window.__tileMapConfirmData || {};
    if (!sel) {
        console.warn('[Location] nessun tile selezionato');
        return;
    }
    var payload = {
        player_id: (typeof window.playerId !== 'undefined' && window.playerId) ? window.playerId : null,
        star_id: data.star_id !== undefined ? data.star_id : null,
        planet_id: data.planet_id !== undefined ? data.planet_id : null,
        region_id: data.region_id !== undefined ? data.region_id : null,
        tile_i: sel.tile_i,
        tile_j: sel.tile_j
    };
    var json = JSON.stringify(payload);
    console.log('[Location] CONFERMA SELEZIONE:', json);

    // 1) Chiudi la modal (simula il click sul pulsante X)
    var closeBtn = shapes['select_location_modal_close_button'];
    if (closeBtn && typeof closeBtn.emit === 'function') {
        try { closeBtn.emit('pointerdown', { target: closeBtn }); } catch (e) {}
    }

    // 2) Popola l'InputDraw con il JSON
    var inputText = shapes['select_location_input_value_text'];
    if (inputText) inputText.text = json;
    var inputBody = objects['select_location_input_body_input'];
    if (inputBody && inputBody.attributes) inputBody.attributes.value = json;

    // 3) Pulsante "Locazione" -> verde + simbolo + non cliccabile
    var btnRect = shapes['select_location_button_rect'];
    var btnText = shapes['select_location_button_text'];
    var rectObj = objects['select_location_button_rect'] || {};
    if (btnRect) {
        var w = rectObj.width || btnRect.width || 160;
        var h = rectObj.height || btnRect.height || 50;
        try {
            btnRect.clear();
            btnRect.beginFill(0x22c55e, 1);
            if (typeof btnRect.drawRoundedRect === 'function') {
                btnRect.drawRoundedRect(0, 0, w, h, 8);
            } else {
                btnRect.drawRect(0, 0, w, h);
            }
            btnRect.endFill();
        } catch (e) {}
        btnRect.eventMode = 'none';
        btnRect.cursor = 'default';
    }
    if (btnText) {
        btnText.text = 'Locazione \u2713';
    }

    // 4) Mostra il pulsante "Annulla" rosso
    ['select_location_cancel_button_rect', 'select_location_cancel_button_text'].forEach(function (uid) {
        if (shapes[uid]) shapes[uid].renderable = true;
        if (objects[uid] && objects[uid].attributes) objects[uid].attributes.renderable = true;
    });
};
