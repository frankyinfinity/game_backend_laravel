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
        (config.orbits || []).forEach(function(r) {
            var g = new PIXI.Graphics();
            g.lineStyle(1, 0x000000, 0.55);
            g.drawCircle(config.cx, config.cy, r);
            panel.addChildAt(g, insertIdx);
            insertIdx++;
        });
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
            s.x = config.cx + p.orbitR * Math.cos(a);
            s.y = config.cy + p.orbitR * Math.sin(a);
            if (p.labelUid) {
                var l = shapes[p.labelUid];
                if (l) {
                    l.x = s.x + 10;
                    l.y = s.y - 8;
                }
            }
        });
        window.__slDetailRaf = requestAnimationFrame(frame);
    }
    window.__slDetailRaf = requestAnimationFrame(frame);
};
