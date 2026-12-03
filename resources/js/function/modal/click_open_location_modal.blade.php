<script>

window['__name__'] = function() {
    const modalUid = '__MODAL_UID__';

    if (typeof AppData !== 'undefined') {
        if (!AppData.open_modals || typeof AppData.open_modals !== 'object') {
            AppData.open_modals = {};
        }
        AppData.open_modals[modalUid] = true;
    }

    // Mostra la modal nella posizione in cui e' stata creata (accanto al pulsante).
    const idsToShow = [
        modalUid + '_body',
        modalUid + '_header',
        modalUid + '_title',
        modalUid + '_close_button',
        modalUid + '_close_text',
        modalUid + '_content_viewport',
    ];

    idsToShow.forEach(function(uid) {
        if (shapes[uid]) {
            shapes[uid].renderable = true;
        }
        if (objects[uid] && objects[uid].attributes) {
            objects[uid].attributes.renderable = true;
        }
    });

    // Contenuto: ripristina la visibilita' iniziale dei figli del viewport
    const viewportUid = modalUid + '_content_viewport';
    const viewportObject = objects[viewportUid];
    if (viewportObject && viewportObject.attributes && Array.isArray(viewportObject.attributes.scroll_child_uids)) {
        const initialRenderables = (viewportObject.attributes.scroll_initial_renderables && typeof viewportObject.attributes.scroll_initial_renderables === 'object')
            ? viewportObject.attributes.scroll_initial_renderables
            : {};

        viewportObject.attributes.scroll_child_uids.forEach(function(uid) {
            const shouldShow = initialRenderables[uid] === undefined ? true : !!initialRenderables[uid];
            if (shapes[uid]) {
                shapes[uid].renderable = shouldShow;
            }
            if (objects[uid] && objects[uid].attributes) {
                objects[uid].attributes.renderable = shouldShow;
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
