// Click su una riga stella della SelectLocationDraw (GridDraw cella).
// Pulisce il contenuto detail precedente (sl_detail_*), poi chiama
// /api/game/star_detail e disegna TabDraw + sistema stellare animato
// nello spazio restante della modal.
// Sweeper continuo: a ogni frame PIXI rimuove dallo stage gli oggetti
// gia' distrutti ma ancora presenti nell'albero (causa di graphicsData/worldTransform null)
if (!window.__slDestroySweeper && typeof app !== 'undefined' && app && app.ticker) {
    window.__slDestroySweeper = true;
    function sweepDeep(node) {
        if (!node || !node.children) return;
        for (var i = node.children.length - 1; i >= 0; i--) {
            var c = node.children[i];
            if (c && c.destroyed) {
                try { node.removeChild(c); } catch (e) {}
            } else {
                sweepDeep(c);
            }
        }
    }
    app.ticker.add(function() {
        try {
            // Profondo solo sulla modal (mainLayer): il resto della mappa e' grosso
            if (typeof mainLayer !== 'undefined' && mainLayer) sweepDeep(mainLayer);
            // Superficiale su app.stage: catcha oggetti distrutti aggiunti in root (check, ecc.)
            if (app.stage && app.stage.children) {
                for (var i = app.stage.children.length - 1; i >= 0; i--) {
                    var c = app.stage.children[i];
                    if (c && c.destroyed) {
                        try { app.stage.removeChild(c); } catch (e) {}
                    }
                }
            }
        } catch (e) {}
    }, null, 100); // priorita' alta: gira PRIMA del render PIXI
    console.log('[Location] destroy sweeper attivato');
}

// Guard nucleare PIXI: metodi Graphics che leggono _geometry.graphicsData
// diventano null-safe se l'oggetto e' stato distrutto (evita graphicsData null)
if (!window.__slPixiGraphicsGuard && typeof PIXI !== 'undefined' && PIXI.Graphics && PIXI.Graphics.prototype) {
    window.__slPixiGraphicsGuard = true;
    var gp = PIXI.Graphics.prototype;
    if (typeof gp.isFastRect === 'function') {
        var _ifr = gp.isFastRect;
        gp.isFastRect = function() {
            if (!this._geometry) return false;
            return _ifr.call(this);
        };
    }
    if (typeof gp._calculateBounds === 'function') {
        var _cb = gp._calculateBounds;
        gp._calculateBounds = function() {
            if (!this._geometry) return;
            return _cb.call(this);
        };
    }
    if (typeof gp.containsPoint === 'function') {
        var _cp = gp.containsPoint;
        gp.containsPoint = function(p) {
            if (!this._geometry) return false;
            return _cp.call(this, p);
        };
    }
    if (typeof gp.updateBatches === 'function') {
        var _ub = gp.updateBatches;
        gp.updateBatches = function() {
            if (!this._geometry || this.destroyed) return;
            return _ub.call(this);
        };
    }
    if (typeof gp._render === 'function') {
        var _r = gp._render;
        gp._render = function(renderer) {
            if (!this._geometry || this.destroyed) return;
            return _r.call(this, renderer);
        };
    }
}

// Logga stack completo degli errori PIXI noti (graphicsData/worldTransform)
if (!window.__slPixiErrorHook) {
    window.__slPixiErrorHook = true;
    window.addEventListener('error', function(e) {
        var msg = (e && e.message) ? e.message : '';
        if (msg.indexOf('graphicsData') !== -1 || msg.indexOf('worldTransform') !== -1) {
            console.error('[PIXI-CRASH] ' + msg);
            if (e.error && e.error.stack) console.error(e.error.stack);
        }
    });
    window.onerror = function(msg, src, line, col, err) {
        var m = String(msg || '');
        if (m.indexOf('graphicsData') !== -1 || m.indexOf('worldTransform') !== -1) {
            console.error('[PIXI-CRASH-onerror] ' + m + ' @' + src + ':' + line);
            if (err && err.stack) console.error(err.stack);
        }
        return false;
    };
    console.log('[Location] pixi error hook attivato');
}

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
    // Una stella selezionata alla volta: le altre sono bloccate (lucchetto)
    if (window.__slSelectedStarId && window.__slSelectedStarId !== data.id) {
        console.log('[Location] stella gia selezionata, click ignorato');
        return;
    }
    window.__slSelectedStarId = data.id;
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
    if (typeof window.__tileMapDestroy === 'function') {
        try { window.__tileMapDestroy(); } catch (e) {}
    }
    // Distruggi le clip mask dei drag-scroll viewport (leak mai pulito)
    try {
        Object.keys(window).forEach(function(k) {
            if (k.indexOf('__viewport_scroll_clip_') === 0) {
                var m = window[k];
                try {
                    if (m && !m.destroyed) {
                        if (m.parent && typeof m.parent.removeChild === 'function') m.parent.removeChild(m);
                        if (m.destroy) m.destroy();
                    }
                } catch (e) {}
                window[k] = null;
            }
        });
    } catch (e) {}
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

    // Figli async (immagine mappa, linee) non tracciati in modalDynamicElements:
    // distruggi per prefisso qualunque shape residuo del pianeta/selezione/tile
    try {
        Object.keys(shapes).forEach(function(uid) {
            if (uid.indexOf('pl_map_') === 0 || uid.indexOf('pl_sel_') === 0 || uid.indexOf('pl_detail_') === 0 || uid.indexOf('pl_conf_') === 0 || uid.indexOf('pl_tile_') === 0) {
                try { destroyShapeLocal(shapes[uid]); } catch (e) {}
                delete shapes[uid];
                delete objects[uid];
            }
        });
    } catch (e) {}

    // Sweep: rimuove dal tree PIXI oggetti distrutti ancora presenti
    // (app.stage e' la root: copre mainLayer e tutto il resto)
    try {
        var stage = (typeof app !== 'undefined' && app && app.stage) ? app.stage : ((typeof mainLayer !== 'undefined' && mainLayer) ? mainLayer : null);
        function sweep(node) {
            if (!node || !node.children) return;
            for (var ci = node.children.length - 1; ci >= 0; ci--) {
                var c = node.children[ci];
                if (c && c.destroyed) {
                    try { node.removeChild(c); } catch (e) {}
                } else {
                    sweep(c);
                }
            }
        }
        if (stage) sweep(stage);
    } catch (e) {}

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

    // 1c) Lucchetti sulle altre stelle + pulsante "Annulla" sotto la griglia
    try {
        var layer = (typeof mainLayer !== 'undefined' && mainLayer) ? mainLayer : ((typeof app !== 'undefined' && app && app.stage) ? app.stage : null);
        if (layer && typeof PIXI !== 'undefined') {
            // Distruggi lucchetti/annulla precedenti
            if (window.__slStarLocks) {
                window.__slStarLocks.forEach(function(o) {
                    try {
                        if (o && !o.destroyed) {
                            if (o.parent && typeof o.parent.removeChild === 'function') o.parent.removeChild(o);
                            if (o.destroy) o.destroy();
                        }
                    } catch (e) {}
                });
            }
            window.__slStarLocks = [];
            if (window.__slCancelBtn) {
                try {
                    if (!window.__slCancelBtn.destroyed) {
                        if (window.__slCancelBtn.parent && typeof window.__slCancelBtn.parent.removeChild === 'function') window.__slCancelBtn.parent.removeChild(window.__slCancelBtn);
                        window.__slCancelBtn.destroy();
                    }
                } catch (e) {}
                window.__slCancelBtn = null;
            }

            var minX = null, maxY = null;
            Object.keys(shapes).forEach(function(uid) {
                if (uid.indexOf('sl_stars_grid_element_') !== 0) return;
                var s = shapes[uid];
                if (!s) return;
                var w = s.width || 0, h = s.height || 0;
                if (minX === null || s.x < minX) minX = s.x;
                if (maxY === null || (s.y + h) > maxY) maxY = s.y + h;
                if (uid !== cellUid) {
                    // Overlay scuro + lucchetto sulla cella non selezionata
                    // (interattivo: blocca il click che passerebbe alla cella)
                    var ov = new PIXI.Graphics();
                    ov.beginFill(0x000000, 0.45);
                    ov.drawRect(s.x, s.y, w, h);
                    ov.endFill();
                    ov.eventMode = 'static';
                    ov.hitArea = new PIXI.Rectangle(s.x, s.y, w, h);
                    ov.cursor = 'not-allowed';
                    ov.zIndex = 20340;
                    layer.addChild(ov);
                    window.__slStarLocks.push(ov);
                    var lock = new PIXI.Text('\uD83D\uDD12', { fontSize: 22, fontFamily: 'Arial' });
                    lock.anchor.set(0.5);
                    lock.x = s.x + w - 24;
                    lock.y = s.y + h / 2;
                    lock.zIndex = 20345;
                    layer.addChild(lock);
                    window.__slStarLocks.push(lock);
                }
            });

            // La cella selezionata non deve essere piu' cliccabile
            var selShape = shapes[cellUid];
            if (selShape) {
                selShape.eventMode = 'none';
                selShape.cursor = 'default';
            }

            // Pulsante "Annulla" proprio sotto il viewport del GridDraw
            var gridShape = shapes['sl_stars_grid_viewport'] || shapes['sl_stars_grid'];
            var btnW = 150, btnH = 38;
            var btnX = minX, btnY = maxY + 12;
            if (gridShape) {
                var gw = gridShape.width || 0, gh = gridShape.height || 0;
                if (gw > 0 && gh > 0) {
                    btnX = gridShape.x;
                    btnY = gridShape.y + gh + 8;
                }
            }
            if (minX !== null && maxY !== null) {
                var btn = new PIXI.Graphics();
                btn.beginFill(0xDC2626, 1);
                btn.drawRoundedRect(btnX, btnY, btnW, btnH, 8);
                btn.endFill();
                btn.lineStyle(2, 0x7F1D1D, 1);
                btn.drawRoundedRect(btnX, btnY, btnW, btnH, 8);
                btn.eventMode = 'static';
                btn.cursor = 'pointer';
                btn.zIndex = 20350;
                layer.addChild(btn);
                var btnText = new PIXI.Text('Annulla', { fontSize: 16, fill: 0xF9FAFB, fontFamily: 'Arial', fontWeight: 'bold' });
                btnText.anchor.set(0.5);
                btnText.x = btnX + btnW / 2;
                btnText.y = btnY + btnH / 2;
                btnText.zIndex = 20351;
                layer.addChild(btnText);
                window.__slStarLocks.push(btnText);
                btn.on('pointerdown', function() {
                    if (typeof window.__locationCancel === 'function') window.__locationCancel();
                });
                window.__slCancelBtn = btn;
                window.__slStarLocks.push(btn);
                if (layer.sortChildren) layer.sortChildren();
            }
        }
    } catch (e) { console.error('[Location] errore lucchetti/annulla', e); }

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

// Pulizia degli elementi JS della location modal (strike tab, lucchetti,
// pulsante annulla, check, mappa) - chiamata alla chiusura della modal (X).
window.__locationModalCleanup = function() {
    if (window.__slDetailRaf) {
        cancelAnimationFrame(window.__slDetailRaf);
        window.__slDetailRaf = null;
    }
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
    if (window.__slStarLocks) {
        window.__slStarLocks.forEach(function(o) {
            try {
                if (o && !o.destroyed) {
                    if (o.parent && typeof o.parent.removeChild === 'function') o.parent.removeChild(o);
                    if (o.destroy) o.destroy();
                }
            } catch (e) {}
        });
        window.__slStarLocks = [];
    }
    if (window.__slCancelBtn) {
        try {
            if (!window.__slCancelBtn.destroyed) {
                if (window.__slCancelBtn.parent && typeof window.__slCancelBtn.parent.removeChild === 'function') window.__slCancelBtn.parent.removeChild(window.__slCancelBtn);
                window.__slCancelBtn.destroy();
            }
        } catch (e) {}
        window.__slCancelBtn = null;
    }
    if (window.__slStarCheck) {
        try {
            if (!window.__slStarCheck.destroyed) {
                if (window.__slStarCheck.parent && typeof window.__slStarCheck.parent.removeChild === 'function') window.__slStarCheck.parent.removeChild(window.__slStarCheck);
                window.__slStarCheck.destroy();
            }
        } catch (e) {}
        window.__slStarCheck = null;
    }
    if (typeof window.__planetMapDestroy === 'function') {
        try { window.__planetMapDestroy(); } catch (e) {}
    }
    if (typeof window.__tileMapDestroy === 'function') {
        try { window.__tileMapDestroy(); } catch (e) {}
    }
    try {
        Object.keys(window).forEach(function(k) {
            if (k.indexOf('__viewport_scroll_clip_') === 0) {
                var m = window[k];
                try {
                    if (m && !m.destroyed) {
                        if (m.parent && typeof m.parent.removeChild === 'function') m.parent.removeChild(m);
                        if (m.destroy) m.destroy();
                    }
                } catch (e) {}
                window[k] = null;
            }
        });
    } catch (e) {}
    window.__slSelectedStarId = null;
    window.slTabLocked = { pianeta: false, region: true, luogo: true };
    window.slActiveTab = 'pianeta';
};

// Annulla la selezione stella: pulisce TUTTO (anche la griglia) e ridisegna
// da capo chiamando select_location_items (come all'apertura della modal).
window.__locationCancel = function() {
    var modalUid = window.__locationModalUid;
    if (!modalUid) return;
    console.log('[Location] annulla selezione stella');

    if (window.__slDetailRaf) {
        cancelAnimationFrame(window.__slDetailRaf);
        window.__slDetailRaf = null;
    }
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
    if (typeof window.__planetMapDestroy === 'function') {
        try { window.__planetMapDestroy(); } catch (e) {}
    }
    if (typeof window.__tileMapDestroy === 'function') {
        try { window.__tileMapDestroy(); } catch (e) {}
    }
    try {
        Object.keys(window).forEach(function(k) {
            if (k.indexOf('__viewport_scroll_clip_') === 0) {
                var m = window[k];
                try {
                    if (m && !m.destroyed) {
                        if (m.parent && typeof m.parent.removeChild === 'function') m.parent.removeChild(m);
                        if (m.destroy) m.destroy();
                    }
                } catch (e) {}
                window[k] = null;
            }
        });
    } catch (e) {}
    if (window.__slStarLocks) {
        window.__slStarLocks.forEach(function(o) {
            try {
                if (o && !o.destroyed) {
                    if (o.parent && typeof o.parent.removeChild === 'function') o.parent.removeChild(o);
                    if (o.destroy) o.destroy();
                }
            } catch (e) {}
        });
        window.__slStarLocks = [];
    }
    if (window.__slCancelBtn) {
        try {
            if (!window.__slCancelBtn.destroyed) {
                if (window.__slCancelBtn.parent && typeof window.__slCancelBtn.parent.removeChild === 'function') window.__slCancelBtn.parent.removeChild(window.__slCancelBtn);
                window.__slCancelBtn.destroy();
            }
        } catch (e) {}
        window.__slCancelBtn = null;
    }
    if (window.__slStarCheck) {
        try {
            if (!window.__slStarCheck.destroyed) {
                if (window.__slStarCheck.parent && typeof window.__slStarCheck.parent.removeChild === 'function') window.__slStarCheck.parent.removeChild(window.__slStarCheck);
                window.__slStarCheck.destroy();
            }
        } catch (e) {}
        window.__slStarCheck = null;
    }

    function destroyShapeCancel(s) {
        if (!s || typeof s.destroy !== 'function' || s.destroyed) return;
        try {
            if (s.parent && typeof s.parent.removeChild === 'function') s.parent.removeChild(s);
        } catch (e) {}
        try { s.destroy(); } catch (e) {}
    }
    var dyn = (window.modalDynamicElements && window.modalDynamicElements[modalUid]) || [];
    for (var i = dyn.length - 1; i >= 0; i--) {
        var uid = dyn[i];
        var shape = shapes[uid];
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
        try { destroyShapeCancel(shape); } catch (e) {}
        delete shapes[uid];
        delete objects[uid];
        dyn.splice(i, 1);
    }
    if (window.modalDynamicElements) window.modalDynamicElements[modalUid] = [];

    // Figli async (immagine mappa, linee, tile) non tracciati: distruggi per prefisso
    try {
        Object.keys(shapes).forEach(function(uid) {
            if (uid.indexOf('pl_map_') === 0 || uid.indexOf('pl_sel_') === 0 || uid.indexOf('pl_detail_') === 0 || uid.indexOf('pl_conf_') === 0 || uid.indexOf('pl_tile_') === 0) {
                try { destroyShapeCancel(shapes[uid]); } catch (e) {}
                delete shapes[uid];
                delete objects[uid];
            }
        });
    } catch (e) {}

    try {
        var stage = (typeof app !== 'undefined' && app && app.stage) ? app.stage : ((typeof mainLayer !== 'undefined' && mainLayer) ? mainLayer : null);
        function sweep(node) {
            if (!node || !node.children) return;
            for (var ci = node.children.length - 1; ci >= 0; ci--) {
                var c = node.children[ci];
                if (c && c.destroyed) {
                    try { node.removeChild(c); } catch (e) {}
                } else {
                    sweep(c);
                }
            }
        }
        if (stage) sweep(stage);
    } catch (e) { console.error('[Location] sweep errore', e); }

    var viewportObject = objects[modalUid + '_content_viewport'];
    if (viewportObject && viewportObject.attributes) {
        var a = viewportObject.attributes;
        a.scroll_child_uids = [];
        a.scroll_base_positions_x = {};
        a.scroll_base_positions_y = {};
        a.scroll_item_widths = {};
        a.scroll_item_heights = {};
        a.scroll_base_points = {};
        a.scroll_initial_renderables = {};
        a.scroll_content_left = a.scroll_viewport_left;
        a.scroll_content_right = a.scroll_viewport_left;
        a.scroll_content_top = a.scroll_viewport_top;
        a.scroll_content_bottom = a.scroll_viewport_top;
    }

    window.__slSelectedStarId = null;
    window.slTabLocked = { pianeta: false, region: true, luogo: true };
    window.slActiveTab = 'pianeta';

    var fnName = 'addElementsToModal_' + modalUid;
    if (typeof $ !== 'undefined' && window.BACK_URL) {
        $.ajax({
            url: window.BACK_URL + '/api/game/select_location_items',
            type: 'POST',
            dataType: 'json',
            data: { modal_uid: modalUid },
            success: function(res) {
                if (res && res.success && Array.isArray(res.items) && typeof window[fnName] === 'function') {
                    window[fnName](res.items);
                }
                if (res && res.scroll_init_js) {
                    try { (new Function(res.scroll_init_js))(); } catch (e) {
                        console.error('[Location] scroll_init_js errore', e);
                    }
                }
            },
            error: function() {
                console.error('[Location] select_location_items errore');
            }
        });
    }
};
