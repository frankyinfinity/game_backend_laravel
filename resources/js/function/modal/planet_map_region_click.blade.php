// Click su una regione della mappa pianeta (tab Region).
// A OGNI click: 1) tutti i bordi precedenti rimossi 2) card cancellata
// 3) bordo della cella cliccata colorato 4) card ridisegnata.
// "Conferma Selezione" -> terza tab (luogo) con card pianeta+regione
// e pulsante rosso "Torna indietro" che riporta alla tab Region
// con la regione gia' selezionata (bordo + card).
(function () {
    var REGIONS = __REGIONS_JSON__;
    var PLANET = __PLANET_JSON__;
    var CARD_UID = 'pl_map_region_card';

    function renderLayer() {
        return (typeof mainLayer !== 'undefined' && mainLayer)
            ? mainLayer
            : ((typeof app !== 'undefined' && app && app.stage) ? app.stage : null);
    }

    // Distrugge uno shape PIXI rimuovendolo PRIMA dal parent: evita che
    // oggetti distrutti restino nell'albero di render (errore graphicsData/worldTransform)
    function destroyShape(s) {
        if (!s || typeof s.destroy !== 'function' || s.destroyed) return;
        try {
            if (s.parent && typeof s.parent.removeChild === 'function') {
                s.parent.removeChild(s);
            }
        } catch (e) {}
        try { s.destroy(); } catch (e) {}
    }

    function destroyUid(uid) {
        try { destroyShape(shapes[uid]); } catch (e) {}
        delete shapes[uid];
        delete objects[uid];
    }

    // Registra un oggetto JS in shapes/objects cosi' slSwitchTab puo'
    // mostrare/nascondere con tab_uid.
    function registerObject(uid, display, x, y, tabUid, renderable) {
        shapes[uid] = display;
        objects[uid] = {
            uid: uid, x: x, y: y, type: 'rectangle',
            attributes: { tab_uid: tabUid, renderable: renderable !== false }
        };
        if (display) display.renderable = renderable !== false;
    }

    function destroyCard() {
        var uids = window.__planetMapCardUids || [];
        for (var i = 0; i < uids.length; i++) destroyUid(uids[i]);
        window.__planetMapCardUids = [];
        destroyUid(CARD_UID);
    }

    // --- Hit-area invisibili: un quadrato per ogni regione della griglia ---
    function destroySquares() {
        var arr = window.__planetMapSquares || [];
        for (var i = 0; i < arr.length; i++) {
            try { destroyShape(arr[i]); } catch (e) {}
        }
        window.__planetMapSquares = [];
        window.__planetMapBorders = {};
        try { destroyShape(window.__planetMapClipMask); } catch (e) {}
        window.__planetMapClipMask = null;
        Object.keys(shapes).forEach(function (uid) {
            if (uid.indexOf('pl_map_hit_') === 0 || uid.indexOf('pl_map_region_border_') === 0) {
                destroyUid(uid);
            }
        });
    }

    function ensureSquares() {
        var layer = renderLayer();
        var imgObj = objects['pl_map_img'];
        var vpObj = objects['pl_map_viewport_content_viewport'];
        if (!layer || !imgObj || !vpObj || !imgObj.width || !imgObj.height) return;

        destroySquares();

        var attrs = vpObj.attributes || {};
        var gridW = attrs.region_grid_w || 1;
        var gridH = attrs.region_grid_h || 1;
        var cellW = imgObj.width / gridW;
        var cellH = imgObj.height / gridH;
        var vpShape = shapes['pl_map_viewport_content_viewport'];

        window.__planetMapSquares = [];
        window.__planetMapBorders = {};

        // Maschera di clip del viewport: creata SUBITO (non al primo drag),
        // cosi' l'immagine non sborda mai dal quadrato.
        if (vpShape && typeof vpShape.x === 'number') {
            var mw = (typeof vpShape.width === 'number' && vpShape.width > 0) ? vpShape.width : 800;
            var mh = (typeof vpShape.height === 'number' && vpShape.height > 0) ? vpShape.height : 280;
            var clipMask = new PIXI.Graphics();
            clipMask.beginFill(0xffffff);
            clipMask.drawRect(vpShape.x, vpShape.y, mw, mh);
            clipMask.endFill();
            clipMask.renderable = false;
            layer.addChild(clipMask);
            window.__planetMapClipMask = clipMask;
        }

        for (var ry = 0; ry < gridH; ry++) {
            for (var rx = 0; rx < gridW; rx++) {
                (function (cellRx, cellRy) {
                    var gx = imgObj.x + cellRx * cellW;
                    var gy = imgObj.y + cellRy * cellH;
                    var g = new PIXI.Graphics();
                    g.beginFill(0xffffff, 0.01); // invisibile ma rileva il pointer
                    g.drawRect(0, 0, cellW, cellH); // disegno locale: x/y sullo shape
                    g.endFill();
                    g.x = gx;
                    g.y = gy;
                    g.eventMode = 'static';
                    g.zIndex = 20150; // sopra immagine/linee/bordi
                    if (window.__planetMapClipMask) g.mask = window.__planetMapClipMask;
                    layer.addChild(g);

                    var uid = 'pl_map_hit_' + cellRx + '_' + cellRy;
                    registerObject(uid, g, gx, gy, 'region', true);

                    // Registra nello scroll del viewport (segue il contenuto)
                    if (Array.isArray(attrs.scroll_child_uids) && attrs.scroll_child_uids.indexOf(uid) === -1) {
                        attrs.scroll_child_uids.push(uid);
                        if (!attrs.scroll_base_positions_x) attrs.scroll_base_positions_x = {};
                        if (!attrs.scroll_base_positions_y) attrs.scroll_base_positions_y = {};
                        if (!attrs.scroll_item_widths) attrs.scroll_item_widths = {};
                        if (!attrs.scroll_item_heights) attrs.scroll_item_heights = {};
                        if (!attrs.scroll_initial_renderables) attrs.scroll_initial_renderables = {};
                        attrs.scroll_base_positions_x[uid] = gx;
                        attrs.scroll_base_positions_y[uid] = gy;
                        attrs.scroll_item_widths[uid] = cellW;
                        attrs.scroll_item_heights[uid] = cellH;
                        attrs.scroll_initial_renderables[uid] = true;
                    }

                    // pointerdown: registra la cella + inoltra al viewport (scroll)
                    g.on('pointerdown', function (evt) {
                        var cx = (evt && typeof evt.clientX === 'number') ? evt.clientX
                            : (evt && evt.data && evt.data.originalEvent ? evt.data.originalEvent.clientX : 0);
                        var cy = (evt && typeof evt.clientY === 'number') ? evt.clientY
                            : (evt && evt.data && evt.data.originalEvent ? evt.data.originalEvent.clientY : 0);
                        window.__planetMapPending = { rx: cellRx, ry: cellRy, x: cx, y: cy };
                        if (vpShape && typeof vpShape.emit === 'function') {
                            try { vpShape.emit('pointerdown', evt); } catch (e) {}
                        }
                    });

                    window.__planetMapSquares.push(g);
                })(rx, ry);
            }
        }

        // Applica la maschera a immagine e linee della mappa (create dal renderer).
        // Esclude la card regione (pl_map_rcard_*): e' SOTTO il viewport, non va mascherata.
        if (window.__planetMapClipMask) {
            Object.keys(shapes).forEach(function (uid) {
                if (uid.indexOf('pl_map_') === 0 && uid.indexOf('pl_map_rcard_') !== 0 && shapes[uid] && shapes[uid].mask !== window.__planetMapClipMask) {
                    shapes[uid].mask = window.__planetMapClipMask;
                }
            });
        }
    }

    ensureSquares();

    // Lo sprite immagine carica async: riprova ad applicare la maschera
    [300, 1000, 3000].forEach(function (ms) {
        setTimeout(function () {
            if (!window.__planetMapClipMask) return;
            Object.keys(shapes).forEach(function (uid) {
                if (uid.indexOf('pl_map_') === 0 && uid.indexOf('pl_map_rcard_') !== 0 && shapes[uid] && shapes[uid].mask !== window.__planetMapClipMask) {
                    shapes[uid].mask = window.__planetMapClipMask;
                }
            });
        }, ms);
    });

    // Pulizia completa (es. "Torna indietro" o cambio pianeta)
    window.__planetMapDestroy = function () {
        destroySquares();
        destroyCard();
        window.__planetMapPending = null;
        window.__planetMapSelected = null;
    };

    // Listener globale: al pointerup, se nessun drag, seleziona la cella
    // registrata dal pointerdown della hit-area (rx/ry diretti, nessun calcolo).
    if (!window.__planetMapUpBound) {
        window.__planetMapUpBound = true;
        window.addEventListener('pointerup', function (e) {
            var pending = window.__planetMapPending;
            window.__planetMapPending = null;
            if (!pending || !window.__planetMapApplyCell) return;
            var movedX = Math.abs((e.clientX || 0) - pending.x);
            var movedY = Math.abs((e.clientY || 0) - pending.y);
            if (movedX > 6 || movedY > 6) return; // era un drag: niente click
            try {
                window.__planetMapApplyCell(pending.rx, pending.ry);
            } catch (err) {
                console.error('[Location] errore click hit-area', err);
            }
        });
    }

    // Applica la selezione di una cella (rx, ry): bordi rimossi + card.
    window.__planetMapApplyCell = function (rx, ry) {
        var layer = renderLayer();
        var imgObj = objects['pl_map_img'];
        var vpObj = objects['pl_map_viewport_content_viewport'];
        if (!layer || !imgObj || !vpObj || !imgObj.width || !imgObj.height) return;

        var attrs = vpObj.attributes || {};
        var gridW = attrs.region_grid_w || 1;
        var gridH = attrs.region_grid_h || 1;
        if (rx < 0 || rx >= gridW || ry < 0 || ry >= gridH) return;

        var cellW = imgObj.width / gridW;
        var cellH = imgObj.height / gridH;

        var region = null;
        for (var i = 0; i < REGIONS.length; i++) {
            if (REGIONS[i].x === rx && REGIONS[i].y === ry) { region = REGIONS[i]; break; }
        }

        window.__planetMapSelected = { rx: rx, ry: ry, region: region };

        function borderUidFor(cx, cy) { return 'pl_map_region_border_' + cx + '_' + cy; }

        function drawBorder(cx, cy, color) {
            var uid = borderUidFor(cx, cy);
            destroyUid(uid);
            var gx = imgObj.x + cx * cellW;
            var gy = imgObj.y + cy * cellH;
            var g = new PIXI.Graphics();
            g.lineStyle(4, color);
            g.drawRect(0, 0, cellW, cellH); // disegno locale: x/y sullo shape
            g.x = gx;
            g.y = gy;
            g.eventMode = 'passive';
            g.zIndex = 20145; // sotto i quadrati hit-area (20150)
            if (window.__planetMapClipMask) g.mask = window.__planetMapClipMask;
            layer.addChild(g);
            registerObject(uid, g, gx, gy, 'region', true);
            window.__planetMapBorders[uid] = { rx: cx, ry: cy };

            // Registra nello scroll del viewport (segue il contenuto)
            if (Array.isArray(attrs.scroll_child_uids) && attrs.scroll_child_uids.indexOf(uid) === -1) {
                attrs.scroll_child_uids.push(uid);
                if (!attrs.scroll_base_positions_x) attrs.scroll_base_positions_x = {};
                if (!attrs.scroll_base_positions_y) attrs.scroll_base_positions_y = {};
                if (!attrs.scroll_item_widths) attrs.scroll_item_widths = {};
                if (!attrs.scroll_item_heights) attrs.scroll_item_heights = {};
                if (!attrs.scroll_initial_renderables) attrs.scroll_initial_renderables = {};
                attrs.scroll_base_positions_x[uid] = gx;
                attrs.scroll_base_positions_y[uid] = gy;
                attrs.scroll_item_widths[uid] = cellW;
                attrs.scroll_item_heights[uid] = cellH;
                attrs.scroll_initial_renderables[uid] = true;
            }
        }

        // 1) Rimuovi TUTTI i bordi precedenti (ripristina come prima)
        var borders = window.__planetMapBorders || {};
        Object.keys(borders).forEach(function (uid) {
            destroyUid(uid);
            delete borders[uid];
        });
        // 2) Bordo della cella cliccata -> verde
        drawBorder(rx, ry, 0x22C55E);

        // 3) Card: cancella la precedente e ridisegna
        destroyCard();
        var vpShape = shapes['pl_map_viewport_content_viewport'];
        var cardX = (vpShape && typeof vpShape.x === 'number') ? vpShape.x : imgObj.x;
        var cardY = ((vpShape && typeof vpShape.y === 'number' && typeof vpShape.height === 'number')
            ? vpShape.y + vpShape.height
            : imgObj.y + imgObj.height) + 10;
        var cardW = 800;
        var cardH = 110;

        window.__planetMapCardUids = [];
        window.__planetMapCardSeq = (window.__planetMapCardSeq || 0) + 1;
        var seq = window.__planetMapCardSeq;

        function cardUid(suffix) { return 'pl_map_rcard_' + seq + '_' + suffix; }

        var card = new PIXI.Graphics();
        card.beginFill(0xFFFFFF, 0.97);
        card.lineStyle(1, 0xCBD5E1);
        card.drawRoundedRect(cardX, cardY, cardW, cardH, 8);
        card.endFill();
        card.eventMode = 'passive';
        card.zIndex = 20310;
        layer.addChild(card);
        registerObject(cardUid('bg'), card, cardX, cardY, 'region', true);
        window.__planetMapCardUids.push(cardUid('bg'));

        function cardText(str, x, y, size, color, bold) {
            var t = new PIXI.Text(str, {
                fontSize: size || 13,
                fill: color !== undefined ? color : 0x111827,
                fontFamily: 'Consolas',
                fontWeight: bold ? 'bold' : 'normal'
            });
            t.x = x; t.y = y;
            t.zIndex = 20311;
            layer.addChild(t);
            var uid = cardUid('text_' + window.__planetMapCardUids.length);
            registerObject(uid, t, x, y, 'region', true);
            window.__planetMapCardUids.push(uid);
            return t;
        }

        var regName = region && region.name ? region.name : ('Regione ' + rx + ',' + ry);
        cardText('Regione: ' + regName, cardX + 16, cardY + 12, 15, 0x111827, true);
        cardText('Posizione: (' + rx + ', ' + ry + ')', cardX + 16, cardY + 38, 12, 0x475569);
        cardText('ID: ' + (region && region.id ? region.id : '-'), cardX + 16, cardY + 58, 11, 0x94A3B8);

        // Pulsante verde "Conferma Selezione"
        var btnX = cardX + cardW - 190;
        var btnY = cardY + cardH - 48;
        var btn = new PIXI.Graphics();
        btn.beginFill(0x16A34A);
        btn.drawRoundedRect(btnX, btnY, 174, 34, 6);
        btn.endFill();
        btn.eventMode = 'static';
        btn.cursor = 'pointer';
        btn.zIndex = 20312;
        layer.addChild(btn);
        registerObject(cardUid('btn'), btn, btnX, btnY, 'region', true);
        window.__planetMapCardUids.push(cardUid('btn'));
        var btnText = new PIXI.Text('Conferma Selezione', {
            fontSize: 13, fill: 0xFFFFFF, fontFamily: 'Consolas', fontWeight: 'bold'
        });
        btnText.anchor.set(0.5);
        btnText.x = btnX + 87;
        btnText.y = btnY + 17;
        btnText.zIndex = 20313;
        layer.addChild(btnText);
        registerObject(cardUid('btntext'), btnText, btnText.x, btnText.y, 'region', true);
        window.__planetMapCardUids.push(cardUid('btntext'));
        btn.on('pointerdown', function () {
            window.__planetMapConfirm(rx, ry);
        });
    };

    // Conferma: va alla terza tab (luogo) e carica la card via API region_confirm
    window.__planetMapConfirm = function (rx, ry) {
        var sel = window.__planetMapSelected;
        if (!sel || sel.rx !== rx || sel.ry !== ry) return;
        if (!PLANET || !PLANET.id) return;

        if (typeof window.slSetTabState === 'function') {
            window.slSetTabState('region', true);
            window.slSetTabState('luogo', false);
        }
        if (typeof window.slSwitchTab === 'function') {
            window.slSwitchTab('luogo');
        }

        if (typeof $ === 'undefined' || !window.BACK_URL) return;
        $.ajax({
            url: window.BACK_URL + '/api/game/region_confirm',
            type: 'POST',
            dataType: 'json',
            data: { planet_id: PLANET.id, region_x: rx, region_y: ry },
            success: function (res) {
                if (!res || !res.success || !Array.isArray(res.items)) {
                    console.error('[Location] region_confirm: risposta non valida', res);
                    return;
                }
                var modalUid = window.__locationModalUid;
                var fnName = 'addElementsToModal_' + modalUid;
                if (typeof window[fnName] === 'function') {
                    window[fnName](res.items);
                }
                if (res.init_js) {
                    try {
                        (new Function(res.init_js))();
                    } catch (e) {
                        console.error('[Location] region_confirm init_js errore', e);
                    }
                }
            },
            error: function (xhr) {
                console.error('[Location] region_confirm errore', xhr && xhr.status);
            }
        });
    };

    // Torna indietro dalla terza tab: tab Region con selezione attiva
    window.__planetMapBackToRegion = function () {
        // Pulisci gli item JS della mappa tile (hit-area, bordi, card tile)
        if (typeof window.__tileMapDestroy === 'function') {
            try { window.__tileMapDestroy(); } catch (e) {}
        }
        // Pulisci gli item della terza tab (pl_conf_* card conferma + pl_tile_* viewport/immagine/linee)
        var dyn = (window.modalDynamicElements && window.modalDynamicElements[window.__locationModalUid]) || [];
        for (var i = dyn.length - 1; i >= 0; i--) {
            var uid = dyn[i];
            if (uid.indexOf('pl_conf_') !== 0 && uid.indexOf('pl_tile_') !== 0) continue;
            try { destroyShape(shapes[uid]); } catch (e) {}
            delete shapes[uid];
            delete objects[uid];
            dyn.splice(i, 1);
        }
        // Figli async non tracciati (immagine tile)
        try {
            Object.keys(shapes).forEach(function(uid) {
                if (uid.indexOf('pl_tile_') === 0) {
                    try { destroyShape(shapes[uid]); } catch (e) {}
                    delete shapes[uid];
                    delete objects[uid];
                }
            });
        } catch (e) {}

        if (typeof window.slSetTabState === 'function') {
            window.slSetTabState('luogo', true);
            window.slSetTabState('region', false);
        }
        if (typeof window.slSwitchTab === 'function') {
            window.slSwitchTab('region');
        }
        var sel = window.__planetMapSelected;
        if (sel && typeof window.__planetMapApplyCell === 'function') {
            window.__planetMapApplyCell(sel.rx, sel.ry);
        }
    };

    // Compatibilita' con la catena drag-click del viewport (coordinate locali)
    window.__planetMapClick = function (localX, localY) {
        var imgObj = objects['pl_map_img'];
        var vpObj = objects['pl_map_viewport_content_viewport'];
        if (!imgObj || !vpObj || !imgObj.width || !imgObj.height) return;
        var attrs = vpObj.attributes || {};
        var gridW = attrs.region_grid_w || 1;
        var gridH = attrs.region_grid_h || 1;
        var cellW = imgObj.width / gridW;
        var cellH = imgObj.height / gridH;
        var vpShapeNow = shapes['pl_map_viewport_content_viewport'];
        var vpX = (vpShapeNow && typeof vpShapeNow.x === 'number') ? vpShapeNow.x : 0;
        var vpY = (vpShapeNow && typeof vpShapeNow.y === 'number') ? vpShapeNow.y : 0;
        var offX = imgObj.x - vpX;
        var offY = imgObj.y - vpY;
        var rx = Math.floor((localX - offX) / cellW);
        var ry = Math.floor((localY - offY) / cellH);
        window.__planetMapApplyCell(rx, ry);
    };
})();
