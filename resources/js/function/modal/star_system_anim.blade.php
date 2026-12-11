// Animazione orbite pianeti del sistema stellare nella SelectLocationDraw.
// Config: {cx, cy, planets: [{uid, labelUid, orbitR, speed, phase}]}
// — coordinate relative al pannello (i pianeti sono children del pannello).
// Cancella l'animazione precedente se presente.
window.startStarSystemAnimation = function(config) {
    if (window.__slDetailRaf) {
        cancelAnimationFrame(window.__slDetailRaf);
        window.__slDetailRaf = null;
    }

    // Cerchi di orbita neri: children del pannello, sotto i pianeti
    var panel = (typeof shapes !== 'undefined' && config.panelUid) ? shapes[config.panelUid] : null;
    if (panel && panel.addChildAt && typeof PIXI !== 'undefined') {
        var insertIdx = panel.children.length;
        (config.planets || []).forEach(function(p) {
            var s = shapes[p.uid];
            if (!s) return;
            var i = panel.children.indexOf(s);
            if (i > -1 && i < insertIdx) insertIdx = i;
        });
        // Mappa orbita -> pianeta (per click sull'anello)
        var orbitPlanet = {};
        (config.planets || []).forEach(function(p) {
            orbitPlanet[p.orbitR] = p;
        });
        window.__slOrbitCircles = [];
        (config.orbits || []).forEach(function(r) {
            var g = new PIXI.Graphics();
            // Zona cliccabile: anello pieno attorno all'orbita (banda 24px)
            g.beginFill(0x000000, 0.05);
            g.drawCircle(config.cx, config.cy, r + 12);
            g.beginHole();
            g.drawCircle(config.cx, config.cy, Math.max(1, r - 12));
            g.endHole();
            g.endFill();
            // Bordo visibile sottile
            g.lineStyle(1, 0x000000, 0.55);
            g.drawCircle(config.cx, config.cy, r);
            // Click sull'anello: apre la card del pianeta su quell'orbita
            var p = orbitPlanet[r];
            if (p && typeof window.clickPlanetDetail === 'function') {
                g.eventMode = 'static';
                g.cursor = 'pointer';
                g.on('pointerdown', function() {
                    window.clickPlanetDetail({
                        uid: p.uid,
                        attributes: { cell_data: JSON.stringify({ planet_id: p.planet_id }) }
                    });
                });
            }
            panel.addChildAt(g, insertIdx);
            window.__slOrbitCircles.push(g);
            insertIdx++;
        });

        // Pianeti: hitArea ampia + click diretto (non dipende dagli interactives PHP)
        (config.planets || []).forEach(function(p) {
            var s = shapes[p.uid];
            if (!s) return;
            s.hitArea = new PIXI.Circle(0, 0, 14);
            s.eventMode = 'static';
            s.cursor = 'pointer';
            s.on('pointerdown', function() {
                if (typeof window.clickPlanetDetail === 'function') {
                    window.clickPlanetDetail({
                        uid: p.uid,
                        attributes: { cell_data: JSON.stringify({ planet_id: p.planet_id }) }
                    });
                }
            });
        });

        // Evidenziazione pianeta selezionato: anello verde che lo segue
        var selHighlights = {};
        (config.planets || []).forEach(function(p) {
            if (!p.selected) return;
            var g = new PIXI.Graphics();
            g.lineStyle(2, 0x16A34A, 0.95);
            g.drawCircle(0, 0, 13);
            panel.addChild(g);
            selHighlights[p.uid] = g;
        });
        window.__slSelHighlights = selHighlights;
    }

    var elapsed = 0;
    var last = performance.now();
    function frame(now) {
        var dt = (now - last) / 1000;
        last = now;
        elapsed += dt;
        (config.planets || []).forEach(function(p) {
            var s = (typeof shapes !== 'undefined') ? shapes[p.uid] : null;
            if (!s) return;
            var a = p.phase + elapsed * p.speed;
            var px = config.cx + p.orbitR * Math.cos(a);
            var py = config.cy + p.orbitR * Math.sin(a);
            s.x = px;
            s.y = py;
            if (p.labelUid) {
                var l = shapes[p.labelUid];
                if (l) {
                    l.x = px + 10;
                    l.y = py - 8;
                }
            }
            if (window.__slSelHighlights && window.__slSelHighlights[p.uid]) {
                window.__slSelHighlights[p.uid].x = px;
                window.__slSelHighlights[p.uid].y = py;
            }
        });
        window.__slDetailRaf = requestAnimationFrame(frame);
    }
    window.__slDetailRaf = requestAnimationFrame(frame);
};
