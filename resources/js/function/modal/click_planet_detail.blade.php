// Click su un pianeta del sistema stellare (StarSystemDraw).
// Pulisce il container info precedente (pl_detail_*), poi chiama
// /api/game/planet_detail e disegna il container con cerchio pianeta
// colorato (sinistra) e nome + informazioni (destra) sotto il sistema.
window['clickPlanetDetail'] = function(object) {
    var raw = object && object.attributes ? object.attributes.cell_data : null;
    var data = null;
    try {
        data = typeof raw === 'string' ? JSON.parse(raw) : raw;
    } catch (e) {}
    if (!data || !data.planet_id) {
        console.warn('[Location] cell_data mancante per pianeta');
        return;
    }
    console.log('[Location] click pianeta -> id:', data.planet_id);

    // Feedback visivo: pulse del pianeta cliccato
    var clickedShape = (typeof shapes !== 'undefined' && object.uid) ? shapes[object.uid] : null;
    if (clickedShape) {
        clickedShape.scale.set(1.8);
        setTimeout(function() {
            if (clickedShape && !clickedShape.destroyed) clickedShape.scale.set(1);
        }, 250);
    }

    var modalUid = window.__locationModalUid;
    if (!modalUid) {
        console.error('[Location] __locationModalUid non impostato');
        return;
    }

    // 1) Pulisci il container info pianeta precedente (il sistema resta)
    var dyn = (window.modalDynamicElements && window.modalDynamicElements[modalUid]) || [];
    for (var i = dyn.length - 1; i >= 0; i--) {
        var uid = dyn[i];
        if (uid.indexOf('pl_detail_') !== 0) continue;
        try {
            if (shapes[uid] && typeof shapes[uid].destroy === 'function') {
                shapes[uid].destroy();
            }
        } catch (e) {}
        delete shapes[uid];
        delete objects[uid];
        dyn.splice(i, 1);
    }

    // 2) Richiedi il dettaglio pianeta
    if (typeof $ === 'undefined' || !window.BACK_URL) return;
    $.ajax({
        url: window.BACK_URL + '/api/game/planet_detail',
        type: 'POST',
        dataType: 'json',
        data: { planet_id: data.planet_id },
        success: function(res) {
            if (!res || !res.success || !Array.isArray(res.items)) {
                console.error('[Location] planet_detail: risposta non valida', res);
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
            console.error('[Location] planet_detail errore', xhr && xhr.status);
        }
    });
};
