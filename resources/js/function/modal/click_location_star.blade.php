// Click su una riga stella della SelectLocationDraw (GridDraw cella).
// Pulisce il contenuto detail precedente (sl_detail_*), poi chiama
// /api/game/star_detail e disegna TabDraw + sistema stellare animato
// nello spazio restante della modal.
window['clickLocationStar'] = function(cellUid) {
    var obj = (typeof objects !== 'undefined') ? objects[cellUid] : null;
    var raw = obj && obj.attributes ? obj.attributes.cell_data : null;
    var data = null;
    try {
        data = typeof raw === 'string' ? JSON.parse(raw) : raw;
    } catch (e) {}
    if (!data || !data.id) {
        console.warn('[Location] cell_data mancante per', cellUid);
        return;
    }
    console.log('[Location] click stella -> id:', data.id, 'name:', data.name);

    var modalUid = window.__locationModalUid;
    if (!modalUid) {
        console.error('[Location] __locationModalUid non impostato');
        return;
    }

    // 1) Pulisci tutto il contenuto detail precedente (la griglia resta)
    if (window.__slDetailRaf) {
        cancelAnimationFrame(window.__slDetailRaf);
        window.__slDetailRaf = null;
    }
    var dyn = (window.modalDynamicElements && window.modalDynamicElements[modalUid]) || [];
    for (var i = dyn.length - 1; i >= 0; i--) {
        var uid = dyn[i];
        if (uid.indexOf('sl_detail_') !== 0 && uid.indexOf('pl_detail_') !== 0) continue;
        try {
            if (shapes[uid] && typeof shapes[uid].destroy === 'function') {
                shapes[uid].destroy();
            }
        } catch (e) {}
        delete shapes[uid];
        delete objects[uid];
        dyn.splice(i, 1);
    }

    // 2) Richiedi il dettaglio stella (TabDraw + sistema stellare)
    if (typeof $ === 'undefined' || !window.BACK_URL) return;
    $.ajax({
        url: window.BACK_URL + '/api/game/star_detail',
        type: 'POST',
        dataType: 'json',
        data: { star_id: data.id },
        success: function(res) {
            if (!res || !res.success || !Array.isArray(res.items)) {
                console.error('[Location] star_detail: risposta non valida', res);
                return;
            }
            var fnName = 'addElementsToModal_' + modalUid;
            if (typeof window[fnName] === 'function') {
                window[fnName](res.items);
            } else {
                console.error('[Location] renderer non trovato:', fnName);
            }
            if (res.init_js) {
                try {
                    (new Function(res.init_js))();
                } catch (e) {
                    console.error('[Location] init_js errore', e);
                }
            }
        },
        error: function(xhr) {
            console.error('[Location] star_detail errore', xhr && xhr.status);
        }
    });
};
