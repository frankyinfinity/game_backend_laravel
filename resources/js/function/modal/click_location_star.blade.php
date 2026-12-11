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

    // 1) Pulisci TUTTO il contenuto a destra della griglia (la griglia resta)
    if (window.__slDetailRaf) {
        cancelAnimationFrame(window.__slDetailRaf);
        window.__slDetailRaf = null;
    }
    // Strike dinamiche delle tab (non sono item tracciati: vanno distrutte a mano)
    if (window.__slStrikes) {
        Object.keys(window.__slStrikes).forEach(function(t) {
            var g = window.__slStrikes[t];
            try {
                if (g && !g.destroyed) {
                    if (g.parent && typeof g.parent.removeChild === 'function') g.parent.removeChild(g);
                    if (g.destroy) g.destroy();
                }
            } catch (e) {}
        });
        window.__slStrikes = {};
    }
    // Reset stato tab: la nuova TabDraw riparte con Pianeta attiva
    window.slTabLocked = { pianeta: false, region: true, luogo: true };
    window.slActiveTab = 'pianeta';
    // Pulisci elementi JS della mappa pianeta (hit-area, bordi, card, maschera)
    if (typeof window.__planetMapDestroy === 'function') {
        try { window.__planetMapDestroy(); } catch (e) {}
    }
    var dyn = (window.modalDynamicElements && window.modalDynamicElements[modalUid]) || [];
    // Rimuove dallo stage PRIMA di destroy: evita oggetti distrutti
    // ancora presenti nell'albero di render (errore graphicsData/worldTransform)
    function destroyShapeLocal(s) {
        if (!s || typeof s.destroy !== 'function' || s.destroyed) return;
        try {
            if (s.parent && typeof s.parent.removeChild === 'function') {
                s.parent.removeChild(s);
            }
        } catch (e) {}
        try { s.destroy(); } catch (e) {}
    }
    for (var i = dyn.length - 1; i >= 0; i--) {
        var uid = dyn[i];
        // La griglia (celle + chrome) resta: cancella solo il contenuto a destra
        if (uid.indexOf('sl_stars_grid') === 0) continue;
        var shape = shapes[uid];
        // Figli di container tracciati (pianeti, orbite, highlight nel pannello):
        // li distrugge il padre, non vanno distrutti due volte (errore PIXI)
        if (shape && shape.parent) {
            var parentTracked = false;
            for (var pk in shapes) {
                if (shapes[pk] === shape.parent) { parentTracked = true; break; }
            }
            if (parentTracked) {
                delete shapes[uid];
                delete objects[uid];
                dyn.splice(i, 1);
                continue;
            }
        }
        try {
            destroyShapeLocal(shape);
        } catch (e) {}
        delete shapes[uid];
        delete objects[uid];
        dyn.splice(i, 1);
    }

    // 1b) Check verde sulla stella cliccata (sposta il check precedente)
    if (window.__slStarCheck) {
        try { destroyShapeLocal(window.__slStarCheck); } catch (e) {}
        window.__slStarCheck = null;
    }
    var cellShape = shapes[cellUid];
    if (cellShape && typeof PIXI !== 'undefined' && typeof app !== 'undefined' && app.stage) {
        var chk = new PIXI.Text('\u2713', {
            fontSize: 20,
            fill: 0x16A34A,
            fontWeight: 'bold',
            fontFamily: 'Arial'
        });
        chk.anchor.set(0.5);
        chk.x = cellShape.x + (cellShape.width || 0) - 24;
        chk.y = cellShape.y + (cellShape.height || 0) / 2;
        chk.zIndex = 20350;
        app.stage.addChild(chk);
        if (app.stage.sortChildren) app.stage.sortChildren();
        window.__slStarCheck = chk;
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
            try {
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
            } catch (e) {
                console.error('[Location] errore ridisegno star_detail', e);
            }
        },
        error: function(xhr) {
            console.error('[Location] star_detail errore', xhr && xhr.status);
        }
    });
};
