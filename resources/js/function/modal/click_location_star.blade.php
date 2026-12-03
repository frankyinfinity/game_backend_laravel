// Click su una riga stella della SelectLocationDraw (GridDraw cella).
// Viene incluso nella risposta di /api/game/select_location_items dentro
// scroll_init_js ed eseguito via new Function: niente tag <script>.
// Per ora solo console.log di id e nome della stella.
window['clickLocationStar'] = function(cellUid) {
    var obj = (typeof objects !== 'undefined') ? objects[cellUid] : null;
    var raw = obj && obj.attributes ? obj.attributes.cell_data : null;
    try {
        var data = typeof raw === 'string' ? JSON.parse(raw) : raw;
        console.log('[Location] click stella -> id:', data ? data.id : null, 'name:', data ? data.name : null);
    } catch (e) {
        console.log('[Location] click stella (cell_data non parsabile)', cellUid, raw);
    }
};
