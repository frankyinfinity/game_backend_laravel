// Click su un tile della mappa regione (terza tab - luogo).
// A OGNI click: 1) tutti i bordi precedenti rimossi 2) card cancellata
// 3) bordo del tile cliccato colorato 4) card tile ridisegnata con "Conferma".
// "Conferma" -> console.log di star_id, planet_id, region_id, tile_i, tile_j.
(function () {
    var TILES = __TILES_JSON__;
    var REGION = __REGION_JSON__;
    var PLANET = __PLANET_JSON__;
    var STAR_ID = __STAR_ID__;
    var CARD_UID = 'pl_tile_card';

    function renderLayer() {
        return (typeof mainLayer !== 'undefined' && mainLayer)
            ? mainLayer
            : ((typeof app !== 'undefined' && app && app.stage) ? app.stage : null);
    }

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

    function registerObject(uid, display, x, y, tabUid, renderable) {
        shapes[uid] = display;
        objects[uid] = {
            uid: uid, x: x, y: y, type: 'rectangle',
            attributes: { tab_uid: tabUid, renderable: renderable !== false }
        };
        if (display) display.renderable = renderable !== false;
    }

    // Lookup tile per cella: i = riga (ry), j = colonna (rx)
    var tileByCell = {};
    var liquidCells = {};
    TILES.forEach(function (t) {
        tileByCell[t.i + '_' + t.j] = t;
        if (t.liquid) liquidCells[t.i + '_' + t.j] = true;
    });

    function destroyCard() {
        var uids = window.__tileMapCardUids || [];
        for (var i = 0; i < uids.length; i++) destroyUid(uids[i]);
        window.__tileMapCardUids = [];
        destroyUid(CARD_UID);
    }

    function destroySquares() {
        var arr = window.__tileMapSquares || [];
        for (var i = 0; i < arr.length; i++) {
            try { destroyShape(arr[i]); } catch (e) {}
        }
        window.__tileMapSquares = [];
        window.__tileMapBorders = {};
        try { destroyShape(window.__tileMapClipMask); } catch (e) {}
        window.__tileMapClipMask = null;
        Object.keys(shapes).forEach(function (uid) {
            if (uid.indexOf('pl_tile_hit_') === 0 || uid.indexOf('pl_tile_border_') === 0) {
                destroyUid(uid);
            }
        });
    }

    function ensureSquares() {
        var layer = renderLayer();
        var imgObj = objects['pl_tile_img'];
        var vpObj = objects['pl_tile_viewport_content_viewport'];
        if (!layer || !imgObj || !vpObj || !imgObj.width || !imgObj.height) return;

        destroySquares();

        var attrs = vpObj.attributes || {};
        var gridW = attrs.tile_grid_w || (REGION.w || 1);
        var gridH = attrs.tile_grid_h || (REGION.h || 1);
        var cellW = imgObj.width / gridW;
        var cellH = imgObj.height / gridH;
        var vpShape = shapes['pl_tile_viewport_content_viewport'];

        window.__tileMapSquares = [];
        window.__tileMapBorders = {};

        if (vpShape && typeof vpShape.x === 'number') {
            var mw = (typeof vpShape.width === 'number' && vpShape.width > 0) ? vpShape.width : 800;
            var mh = (typeof vpShape.height === 'number' && vpShape.height > 0) ? vpShape.height : 280;
            var clipMask = new PIXI.Graphics();
            clipMask.beginFill(0xffffff);
            clipMask.drawRect(vpShape.x, vpShape.y, mw, mh);
            clipMask.endFill();
            clipMask.renderable = false;
            layer.addChild(clipMask);
            window.__tileMapClipMask = clipMask;
        }

        for (var ry = 0; ry < gridH; ry++) {
            for (var rx = 0; rx < gridW; rx++) {
                // Solo i tile liquidi sono selezionabili
                if (!liquidCells[ry + '_' + rx]) continue;
                (function (cellRx, cellRy) {
                    var gx = imgObj.x + cellRx * cellW;
                    var gy = imgObj.y + cellRy * cellH;
                    var g = new PIXI.Graphics();
                    g.beginFill(0xffffff, 0.01);
                    g.drawRect(0, 0, cellW, cellH);
                    g.endFill();
                    g.x = gx;
                    g.y = gy;
                    g.eventMode = 'static';
                    g.zIndex = 20150;
                    if (window.__tileMapClipMask) g.mask = window.__tileMapClipMask;
                    layer.addChild(g);

                    var uid = 'pl_tile_hit_' + cellRx + '_' + cellRy;
                    registerObject(uid, g, gx, gy, 'luogo', true);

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

                    g.on('pointerdown', function (evt) {
                        var cx = (evt && typeof evt.clientX === 'number') ? evt.clientX
                            : (evt && evt.data && evt.data.originalEvent ? evt.data.originalEvent.clientX : 0);
                        var cy = (evt && typeof evt.clientY === 'number') ? evt.clientY
                            : (evt && evt.data && evt.data.originalEvent ? evt.data.originalEvent.clientY : 0);
                        window.__tileMapPending = { rx: cellRx, ry: cellRy, x: cx, y: cy };
                        if (vpShape && typeof vpShape.emit === 'function') {
                            try { vpShape.emit('pointerdown', evt); } catch (e) {}
                        }
                    });

                    window.__tileMapSquares.push(g);
                })(rx, ry);
            }
        }

        if (window.__tileMapClipMask) {
            Object.keys(shapes).forEach(function (uid) {
                if (uid.indexOf('pl_tile_') === 0 && uid.indexOf('pl_tile_tcard_') !== 0 && shapes[uid] && shapes[uid].mask !== window.__tileMapClipMask) {
                    shapes[uid].mask = window.__tileMapClipMask;
                }
            });
        }
    }

    ensureSquares();
    // L'immagine tile carica async: riprova a creare le hit-area
    // finche' lo sprite non e' disponibile (altrimenti nessun click)
    [300, 800, 1500, 3000].forEach(function (ms) {
        setTimeout(function () {
            if (window.__tileMapSquares && window.__tileMapSquares.length > 0) return;
            try { ensureSquares(); } catch (e) {}
        }, ms);
    });

    // Stesso meccanismo del primo scrollviewport: la maschera viene applicata
    // a tutti gli shape pl_tile_* (immagine, linee, hit-area, bordi) e
    // riapplicata ai retry per l'immagine async.
    function applyMaskToTiles() {
        if (!window.__tileMapClipMask || window.__tileMapClipMask.destroyed) return;
        Object.keys(shapes).forEach(function (uid) {
            if (uid.indexOf('pl_tile_') === 0 && uid.indexOf('pl_tile_tcard_') !== 0 && shapes[uid] && !shapes[uid].destroyed && shapes[uid].mask !== window.__tileMapClipMask) {
                try { shapes[uid].mask = window.__tileMapClipMask; } catch (e) {}
            }
        });
    }
    applyMaskToTiles();
    [300, 800, 1500, 3000, 5000, 8000].forEach(function (ms) {
        setTimeout(applyMaskToTiles, ms);
    });

    window.__tileMapDestroy = function () {
        destroySquares();
        destroyCard();
        window.__tileMapPending = null;
        window.__tileMapSelected = null;
    };

    if (!window.__tileMapUpBound) {
        window.__tileMapUpBound = true;
        window.addEventListener('pointerup', function (e) {
            var pending = window.__tileMapPending;
            window.__tileMapPending = null;
            if (!pending || !window.__tileMapApplyCell) return;
            var movedX = Math.abs((e.clientX || 0) - pending.x);
            var movedY = Math.abs((e.clientY || 0) - pending.y);
            if (movedX > 6 || movedY > 6) return;
            try {
                window.__tileMapApplyCell(pending.rx, pending.ry);
            } catch (err) {
                console.error('[Location] errore click tile', err);
            }
        });
    }

    window.__tileMapApplyCell = function (rx, ry) {
        var layer = renderLayer();
        var imgObj = objects['pl_tile_img'];
        var vpObj = objects['pl_tile_viewport_content_viewport'];
        if (!layer || !imgObj || !vpObj || !imgObj.width || !imgObj.height) return;

        var attrs = vpObj.attributes || {};
        var gridW = attrs.tile_grid_w || (REGION.w || 1);
        var gridH = attrs.tile_grid_h || (REGION.h || 1);
        if (rx < 0 || rx >= gridW || ry < 0 || ry >= gridH) return;

        var cellW = imgObj.width / gridW;
        var cellH = imgObj.height / gridH;

        // Tile alla cella: i = riga (ry), j = colonna (rx)
        var tile = tileByCell[ry + '_' + rx] || null;
        // Solo i tile liquidi sono selezionabili
        if (!tile || !tile.liquid) return;
        var tileI = tile.i;
        var tileJ = tile.j;

        window.__tileMapSelected = { rx: rx, ry: ry, tile: tile, tile_i: tileI, tile_j: tileJ };

        function borderUidFor(cx, cy) { return 'pl_tile_border_' + cx + '_' + cy; }

        function drawBorder(cx, cy, color) {
            var uid = borderUidFor(cx, cy);
            destroyUid(uid);
            var gx = imgObj.x + cx * cellW;
            var gy = imgObj.y + cy * cellH;
            var g = new PIXI.Graphics();
            g.lineStyle(4, color);
            g.drawRect(0, 0, cellW, cellH);
            g.x = gx;
            g.y = gy;
            g.eventMode = 'passive';
            g.zIndex = 20145;
            if (window.__tileMapClipMask) g.mask = window.__tileMapClipMask;
            layer.addChild(g);
            registerObject(uid, g, gx, gy, 'luogo', true);
            window.__tileMapBorders[uid] = { rx: cx, ry: cy };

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

        // 1) Rimuovi TUTTI i bordi precedenti
        var borders = window.__tileMapBorders || {};
        Object.keys(borders).forEach(function (uid) {
            destroyUid(uid);
            delete borders[uid];
        });
        // 2) Bordo del tile cliccato -> verde
        drawBorder(rx, ry, 0x22C55E);

        // 3) Card tile: cancella la precedente e ridisegna
        destroyCard();
        var vpShape = shapes['pl_tile_viewport_content_viewport'];
        var cardX = (vpShape && typeof vpShape.x === 'number') ? vpShape.x : imgObj.x;
        var cardY = ((vpShape && typeof vpShape.y === 'number' && typeof vpShape.height === 'number')
            ? vpShape.y + vpShape.height
            : imgObj.y + imgObj.height) + 10;
        var cardW = 800;
        var cardH = 120;

        window.__tileMapCardUids = [];
        window.__tileMapCardSeq = (window.__tileMapCardSeq || 0) + 1;
        var seq = window.__tileMapCardSeq;

        function cardUid(suffix) { return 'pl_tile_tcard_' + seq + '_' + suffix; }

        var card = new PIXI.Graphics();
        card.beginFill(0xFFFFFF, 0.97);
        card.lineStyle(1, 0xCBD5E1);
        card.drawRoundedRect(cardX, cardY, cardW, cardH, 8);
        card.endFill();
        card.eventMode = 'passive';
        card.zIndex = 20310;
        layer.addChild(card);
        registerObject(cardUid('bg'), card, cardX, cardY, 'luogo', true);
        window.__tileMapCardUids.push(cardUid('bg'));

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
            var uid = cardUid('text_' + window.__tileMapCardUids.length);
            registerObject(uid, t, x, y, 'luogo', true);
            window.__tileMapCardUids.push(uid);
            return t;
        }

        // Immagine tile a sinistra (come il pianeta nella prima card)
        var imgSize = 64;
        var imgX = cardX + 16;
        var imgY = cardY + (cardH - imgSize) / 2;
        if (tile && tile.image && typeof PIXI !== 'undefined') {
            PIXI.Assets.load(tile.image).then(function (texture) {
                if (window.__tileMapCardSeq !== seq) return; // card ridisegnata nel frattempo
                var sp = new PIXI.Sprite(texture);
                sp.x = imgX;
                sp.y = imgY;
                sp.width = imgSize;
                sp.height = imgSize;
                sp.zIndex = 20312;
                layer.addChild(sp);
                var uid = cardUid('tileimg');
                registerObject(uid, sp, imgX, imgY, 'luogo', true);
                window.__tileMapCardUids.push(uid);
            }).catch(function () {});
        } else {
            // Fallback: quadrato colorato
            var fb = new PIXI.Graphics();
            fb.beginFill((tile && tile.color) ? (parseInt(tile.color, 10) || 0x888888) : 0x888888);
            fb.drawRoundedRect(imgX, imgY, imgSize, imgSize, 6);
            fb.endFill();
            fb.zIndex = 20312;
            layer.addChild(fb);
            registerObject(cardUid('tileimg'), fb, imgX, imgY, 'luogo', true);
            window.__tileMapCardUids.push(cardUid('tileimg'));
        }

        // Informazioni a destra dell'immagine
        var infoX = cardX + 100;
        var tileName = tile && tile.name ? tile.name : ('Tile ' + tileI + ',' + tileJ);
        cardText('Tile: ' + tileName, infoX, cardY + 12, 15, 0x111827, true);
        cardText('Posizione: (' + tileI + ', ' + tileJ + ')', infoX, cardY + 38, 12, 0x475569);
        cardText('Regione: ' + (REGION.name || '-'), infoX, cardY + 58, 11, 0x64748B);

        // Dati per il confirm finale (file separato)
        window.__tileMapConfirmData = {
            star_id: STAR_ID,
            planet_id: PLANET ? PLANET.id : null,
            region_id: REGION ? REGION.id : null
        };

        // Pulsante verde "Conferma"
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
        registerObject(cardUid('btn'), btn, btnX, btnY, 'luogo', true);
        window.__tileMapCardUids.push(cardUid('btn'));
        var btnText = new PIXI.Text('Conferma', {
            fontSize: 13, fill: 0xFFFFFF, fontFamily: 'Consolas', fontWeight: 'bold'
        });
        btnText.anchor.set(0.5);
        btnText.x = btnX + 87;
        btnText.y = btnY + 17;
        btnText.zIndex = 20313;
        layer.addChild(btnText);
        registerObject(cardUid('btntext'), btnText, btnText.x, btnText.y, 'luogo', true);
        window.__tileMapCardUids.push(cardUid('btntext'));
        btn.on('pointerdown', function () {
            if (typeof window.__tileMapConfirmFinal === 'function') {
                window.__tileMapConfirmFinal();
            }
        });
    };
})();
