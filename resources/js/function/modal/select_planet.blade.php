// Selezione pianeta (pulsante "Seleziona pianeta" nella card).
// 1) Blocca la tab Pianeta, 2) sblocca la tab Regione,
// 3) Va alla tab Regione e carica il testo del pianeta via /api/game/planet_select.
window.slTabUids = ['pianeta', 'region', 'luogo'];
window.slTabLocked = { pianeta: false, region: true, luogo: true };
window.slActiveTab = 'pianeta';
window.__slStrikes = {};

// Applica bordi attivi, colore testo e strike in base a locked/active
window.slApplyTabVisual = function() {
    if (typeof shapes === 'undefined' || typeof objects === 'undefined') return;
    window.slTabUids.forEach(function(t) {
        var locked = !!window.slTabLocked[t];
        var isActive = (window.slActiveTab === t);
        var bgUid = 'sl_detail_tabs_tab_' + t;
        var txUid = 'sl_detail_tabs_tab_text_' + t;

        ['top', 'bottom', 'left', 'right'].forEach(function(pos) {
            var uid = 'sl_detail_tabs_tab_border_' + pos + '_' + t;
            if (shapes[uid]) shapes[uid].renderable = isActive;
            if (objects[uid] && objects[uid].attributes) {
                objects[uid].attributes.renderable = isActive;
            }
        });

        var ts = shapes[txUid];
        if (ts && ts.style) {
            ts.style.fill = locked ? 0x808080 : 0x000000;
        }
        var bg = shapes[bgUid];
        if (bg) {
            bg.cursor = locked ? 'default' : 'pointer';
        }

        // Strike (linea grigia) per tab bloccate
        // (quella creata da TabDraw esiste gia' in shapes, quelle dinamiche in __slStrikes)
        var strike = window.__slStrikes[t] || shapes['sl_detail_tabs_tab_strike_' + t];
        if (locked && !strike && bg && typeof PIXI !== 'undefined') {
            var bgObj = objects[bgUid] || {};
            var g = new PIXI.Graphics();
            g.beginFill(0x808080);
            g.drawRect(0, 0, Math.max(10, (bgObj.width || 180) - 20), 2);
            g.endFill();
            g.x = bg.x + 10;
            g.y = bg.y + (bgObj.height || 40) / 2;
            g.zIndex = 20300;
            if (typeof app !== 'undefined' && app.stage) {
                app.stage.addChild(g);
            }
            window.__slStrikes[t] = g;
            strike = g;
        }
        if (strike) {
            strike.renderable = locked;
        }
    });
    if (typeof app !== 'undefined' && app.stage && app.stage.sortChildren) {
        app.stage.sortChildren();
    }
};

// Cambia tab attiva: mostra solo gli elementi con tab_uid corrispondente
window.slSwitchTab = function(tabUid) {
    if (window.slTabUids.indexOf(tabUid) === -1) return;
    if (window.slTabLocked[tabUid]) return;
    window.slActiveTab = tabUid;
    Object.keys(objects).forEach(function(uid) {
        // Esclude la chrome delle tab (bg/bordi/testi/strike)
        if (uid.indexOf('sl_detail_tabs_') === 0) return;
        var o = objects[uid];
        if (o && o.attributes && o.attributes.tab_uid) {
            var show = (o.attributes.tab_uid === tabUid);
            if (shapes[uid]) shapes[uid].renderable = show;
            o.attributes.renderable = show;
        }
    });
    window.slApplyTabVisual();
};

// Blocca/sblocca una tab e cabla il click sulle tab sbloccate
window.slSetTabState = function(tabUid, locked) {
    window.slTabLocked[tabUid] = !!locked;
    ['sl_detail_tabs_tab_' + tabUid, 'sl_detail_tabs_tab_text_' + tabUid].forEach(function(u) {
        var s = shapes[u];
        if (!s) return;
        if (locked) {
            if (s.removeAllListeners) s.removeAllListeners('pointerdown');
            s.eventMode = 'passive';
        } else {
            s.eventMode = 'static';
            s.cursor = 'pointer';
            if (s.on) {
                s.on('pointerdown', function() { window.slSwitchTab(tabUid); });
            }
        }
    });
    window.slApplyTabVisual();
};

// Torna indietro dalla tab Regione: blocca Regione, sblocca Pianeta,
// ridisegna StarSystemDraw via API con il pianeta selezionato evidenziato.
window.goBackPlanet = function(starId, planetId) {
    if (!starId) return;
    console.log('[Location] goBackPlanet -> star:', starId, 'planet:', planetId);

    window.slSetTabState('region', true);
    window.slSetTabState('pianeta', false);

    // Pulisci hit-area, bordi e card della mappa pianeta
    if (typeof window.__planetMapDestroy === 'function') {
        try { window.__planetMapDestroy(); } catch (e) {}
    }

    // La card della tab Regione sparisce (pl_sel_* e pl_map_*: viewport, mappa, linee)
    var dyn = (window.modalDynamicElements && window.modalDynamicElements[window.__locationModalUid]) || [];
    for (var i = dyn.length - 1; i >= 0; i--) {
        var uid = dyn[i];
        if (uid.indexOf('pl_sel_') !== 0 && uid.indexOf('pl_map_') !== 0 && uid.indexOf('pl_conf_') !== 0) continue;
        try {
            var s = shapes[uid];
            if (s && typeof s.destroy === 'function' && !s.destroyed) {
                if (s.parent && typeof s.parent.removeChild === 'function') s.parent.removeChild(s);
                s.destroy();
            }
        } catch (e) {}
        delete shapes[uid];
        delete objects[uid];
        dyn.splice(i, 1);
    }

    window.slSwitchTab('pianeta');

    // Ridisegna il sistema stellare (con evidenziazione pianeta)
    if (typeof $ === 'undefined' || !window.BACK_URL) return;
    $.ajax({
        url: window.BACK_URL + '/api/game/star_detail',
        type: 'POST',
        dataType: 'json',
        data: { star_id: starId, planet_id: planetId || 0 },
        success: function(res) {
            if (!res || !res.success || !Array.isArray(res.items)) {
                console.error('[Location] star_detail: risposta non valida', res);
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
                    console.error('[Location] init_js errore', e);
                }
            }
        },
        error: function(xhr) {
            console.error('[Location] star_detail errore', xhr && xhr.status);
        }
    });

    // Ripristina la card del pianeta sulla tab Pianeta
    if (planetId && typeof window.clickPlanetDetail === 'function') {
        window.clickPlanetDetail({
            uid: null,
            attributes: { cell_data: JSON.stringify({ planet_id: planetId }) }
        });
    }
};

window.selectPlanet = function(planetId) {
    if (!planetId) return;
    console.log('[Location] selectPlanet -> id:', planetId);

    // 1) Blocca Pianeta, 2) sblocca Regione, 3) vai a Regione
    window.slSetTabState('pianeta', true);
    window.slSetTabState('region', false);

    // La card del pianeta (pl_detail_*) e la mappa (pl_map_*) spariscono
    if (typeof window.__planetMapDestroy === 'function') {
        try { window.__planetMapDestroy(); } catch (e) {}
    }
    var dyn = (window.modalDynamicElements && window.modalDynamicElements[window.__locationModalUid]) || [];
    for (var i = dyn.length - 1; i >= 0; i--) {
        var uid = dyn[i];
        if (uid.indexOf('pl_detail_') !== 0 && uid.indexOf('pl_map_') !== 0 && uid.indexOf('pl_conf_') !== 0) continue;
        try {
            var s = shapes[uid];
            if (s && typeof s.destroy === 'function' && !s.destroyed) {
                if (s.parent && typeof s.parent.removeChild === 'function') s.parent.removeChild(s);
                s.destroy();
            }
        } catch (e) {}
        delete shapes[uid];
        delete objects[uid];
        dyn.splice(i, 1);
    }

    window.slSwitchTab('region');

    // 4) API: items del tab Regione (per ora: testo del pianeta)
    if (typeof $ === 'undefined' || !window.BACK_URL) return;
    $.ajax({
        url: window.BACK_URL + '/api/game/planet_select',
        type: 'POST',
        dataType: 'json',
        data: { planet_id: planetId },
        success: function(res) {
            if (!res || !res.success || !Array.isArray(res.items)) {
                console.error('[Location] planet_select: risposta non valida', res);
                return;
            }
            var modalUid = window.__locationModalUid;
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
            console.error('[Location] planet_select errore', xhr && xhr.status);
        }
    });
};
