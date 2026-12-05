// Animazione orbite pianeti del sistema stellare nella SelectLocationDraw.
// Config: {cx, cy, planets: [{uid, orbitR, speed, phase}]} — coordinate
// relative al pannello (i pianeti sono children del pannello).
// Cancella l'animazione precedente se presente.
window.startStarSystemAnimation = function(config) {
    if (window.__slDetailRaf) {
        cancelAnimationFrame(window.__slDetailRaf);
        window.__slDetailRaf = null;
    }
    var t0 = performance.now();
    function frame(now) {
        var dt = (now - t0) / 1000;
        t0 = now;
        (config.planets || []).forEach(function(p) {
            var s = (typeof shapes !== 'undefined') ? shapes[p.uid] : null;
            if (!s) return;
            var a = p.phase + dt * p.speed;
            s.x = config.cx + p.orbitR * Math.cos(a);
            s.y = config.cy + p.orbitR * Math.sin(a);
        });
        window.__slDetailRaf = requestAnimationFrame(frame);
    }
    window.__slDetailRaf = requestAnimationFrame(frame);
};
