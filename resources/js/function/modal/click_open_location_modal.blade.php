<script>

window['__name__'] = function() {
    const modalUid = '__MODAL_UID__';
    const viewportUid = modalUid + '_content_viewport';

    // Renderer condiviso per gli items del contenuto (js/function/modal/add_elements_to_modal.blade.php)
    // __INCLUDE_ADD_ELEMENTS_TO_MODAL__
    const addElementsFunctionName = 'addElementsToModal_' + modalUid;
    window[addElementsFunctionName] = window.__createAddElementsToModalRenderer(modalUid, 'Location');
    window.__locationModalUid = modalUid;

    // Uid disegnati in precedenza (per pulire il dettaglio stella sl_detail_*)
    const prevDynamicUids = (window.modalDynamicElements && window.modalDynamicElements[modalUid]) || [];
    if (!window.modalDynamicElements) window.modalDynamicElements = {};
    window.modalDynamicElements[modalUid] = [];

    if (typeof AppData !== 'undefined') {
        if (!AppData.open_modals || typeof AppData.open_modals !== 'object') {
            AppData.open_modals = {};
        }
        AppData.open_modals[modalUid] = true;
    }

    // Ad ogni click la modal riparte vuota: distrugge i contenuti precedenti
    const viewportObject = objects[viewportUid];
    if (viewportObject && viewportObject.attributes && Array.isArray(viewportObject.attributes.scroll_child_uids)) {
        viewportObject.attributes.scroll_child_uids.forEach(function(uid) {
            if (shapes[uid] && typeof shapes[uid].destroy === 'function') {
                shapes[uid].destroy();
            }
            delete shapes[uid];
            delete objects[uid];
        });

        viewportObject.attributes.scroll_child_uids = [];
        viewportObject.attributes.scroll_base_positions_x = {};
        viewportObject.attributes.scroll_base_positions_y = {};
        viewportObject.attributes.scroll_item_widths = {};
        viewportObject.attributes.scroll_item_heights = {};
        viewportObject.attributes.scroll_base_points = {};
        viewportObject.attributes.scroll_initial_renderables = {};
        viewportObject.attributes.scroll_content_left = viewportObject.attributes.scroll_viewport_left;
        viewportObject.attributes.scroll_content_right = viewportObject.attributes.scroll_viewport_left;
        viewportObject.attributes.scroll_content_top = viewportObject.attributes.scroll_viewport_top;
        viewportObject.attributes.scroll_content_bottom = viewportObject.attributes.scroll_viewport_top;
    }

    // Pulisce il check stella precedente
    if (window.__slStarCheck) {
        try { window.__slStarCheck.destroy(); } catch (e) {}
        window.__slStarCheck = null;
    }

    // Pulisce il dettaglio stella precedente (non fa parte dello scroll)
    if (window.__slDetailRaf) {
        cancelAnimationFrame(window.__slDetailRaf);
        window.__slDetailRaf = null;
    }
    prevDynamicUids.forEach(function(uid) {
        if (uid.indexOf('sl_detail_') !== 0 && uid.indexOf('pl_detail_') !== 0) return;
        try {
            if (shapes[uid] && typeof shapes[uid].destroy === 'function') {
                shapes[uid].destroy();
            }
        } catch (e) {}
        delete shapes[uid];
        delete objects[uid];
    });

    // Mostra la modal nella posizione in cui e' stata creata (accanto al pulsante)
    const idsToShow = [
        modalUid + '_body',
        modalUid + '_header',
        modalUid + '_title',
        modalUid + '_close_button',
        modalUid + '_close_text',
        viewportUid,
    ];

    idsToShow.forEach(function(uid) {
        if (shapes[uid]) {
            shapes[uid].renderable = true;
        }
        if (objects[uid] && objects[uid].attributes) {
            objects[uid].attributes.renderable = true;
        }
    });

    // Richiede al backend gli items da disegnare (5 Text random):
    // il renderer condiviso offsetta le coordinate sul viewport e registra lo scroll metadata.
    if (typeof $ !== 'undefined' && window.BACK_URL) {
        $.ajax({
            url: window.BACK_URL + '/api/game/select_location_items',
            type: 'POST',
            dataType: 'json',
            data: { modal_uid: modalUid },
            success: function(res) {
                if (res && res.success && Array.isArray(res.items)) {
                    window[addElementsFunctionName](res.items);
                }
                // JS di scroll della griglia (definisce scroll_up/down_<uid>)
                if (res && res.scroll_init_js) {
                    try {
                        (new Function(res.scroll_init_js))();
                    } catch (e) {
                        console.error('select_location_items: errore scroll_init_js', e);
                    }
                }
            },
            error: function() {
                console.error('select_location_items: errore nella richiesta API');
            }
        });
    }

    if (typeof window.refreshAllModalViewportMasks === 'function') {
        window.refreshAllModalViewportMasks();
    }
    if (typeof window.reapplyOpenModalsState === 'function') {
        window.reapplyOpenModalsState();
    }

    // Pulizia handler di scroll residui
    const moveHandlerName = '__modal_scroll_move_' + modalUid;
    const upHandlerName = '__modal_scroll_up_' + modalUid;
    if (window[moveHandlerName]) {
        window.removeEventListener('pointermove', window[moveHandlerName]);
    }
    if (window[upHandlerName]) {
        window.removeEventListener('pointerup', window[upHandlerName]);
        window.removeEventListener('pointercancel', window[upHandlerName]);
        window.removeEventListener('mouseup', window[upHandlerName]);
        window.removeEventListener('blur', window[upHandlerName]);
    }
    window['__modal_scroll_drag_' + modalUid] = null;

    window.__disableGlobalPan = true;
};

window['__name__']();

</script>
