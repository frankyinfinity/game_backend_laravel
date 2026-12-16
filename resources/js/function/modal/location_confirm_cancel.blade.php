// Ripristina il pulsante "Locazione" allo stato iniziale (blu, cliccabile, testo "Locazione"),
// nasconde il pulsante "Annulla" e svuota l'InputDraw. Chiamata dal pulsante Annulla.
window.__locationConfirmCancel = function () {
    var btnRect = shapes['select_location_button_rect'];
    var btnText = shapes['select_location_button_text'];
    var rectObj = objects['select_location_button_rect'] || {};
    if (btnRect) {
        var w = rectObj.width || btnRect.width || 160;
        var h = rectObj.height || btnRect.height || 50;
        try {
            btnRect.clear();
            btnRect.beginFill(0x3b82f6, 1);
            if (typeof btnRect.drawRoundedRect === 'function') {
                btnRect.drawRoundedRect(0, 0, w, h, 8);
            } else {
                btnRect.drawRect(0, 0, w, h);
            }
            btnRect.endFill();
        } catch (e) {}
        btnRect.eventMode = 'static';
        btnRect.cursor = 'pointer';
    }
    if (btnText) {
        btnText.text = 'Locazione';
    }
    // Nascondi Annulla
    ['select_location_cancel_button_rect', 'select_location_cancel_button_text'].forEach(function (uid) {
        if (shapes[uid]) shapes[uid].renderable = false;
        if (objects[uid] && objects[uid].attributes) objects[uid].attributes.renderable = false;
    });
    // Svuota l'input
    var inputText = shapes['select_location_input_value_text'];
    if (inputText) inputText.text = '';
    var inputBody = objects['select_location_input_body_input'];
    if (inputBody && inputBody.attributes) inputBody.attributes.value = '';
};
