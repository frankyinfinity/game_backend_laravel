// Conferma finale selezione tile: console.log + alert degli id selezionati.
// Legge i dati da window.__tileMapSelected e window.__tileMapConfirmData
// (impostati da region_tile_click.blade.php).
window.__tileMapConfirmFinal = function () {
    var sel = window.__tileMapSelected;
    var data = window.__tileMapConfirmData || {};
    if (!sel) {
        console.warn('[Location] nessun tile selezionato');
        return;
    }
    var payload = {
        star_id: data.star_id !== undefined ? data.star_id : null,
        planet_id: data.planet_id !== undefined ? data.planet_id : null,
        region_id: data.region_id !== undefined ? data.region_id : null,
        tile_i: sel.tile_i,
        tile_j: sel.tile_j
    };
    console.log('[Location] CONFERMA SELEZIONE:', JSON.stringify(payload));
    console.log('[Location] ids selezionati:', payload);
    alert('Selezione confermata:\n' + JSON.stringify(payload, null, 2));
};
