<script>

    window['__name__'] = function() {

        let action = '__action__';
        let entityUid = '__ENTITY_UID__';
        let port = '__port__';
        
        if (!port) {
            console.error('WebSocket port not found for this entity');
            return;
        }

        // Legge la posizione corrente dal TileDraw dedicato (position_tile),
        // aggiornato a ogni step del movimento dal container entity.
        let positionTileUid = entityUid + '_position_tile';
        let positionTileObj = (typeof objects !== 'undefined') ? objects[positionTileUid] : null;
        let attrs = (positionTileObj && positionTileObj.attributes) ? positionTileObj.attributes : {};
        let currentI = parseInt(attrs.tile_i, 10);
        let currentJ = parseInt(attrs.tile_j, 10);
        let mapDetailId = attrs.map_detail_id || '__MAP_DETAIL_ID__';

        if (!Number.isFinite(currentI) || !Number.isFinite(currentJ)) {
            console.error('[Movement] Impossibile leggere posizione corrente entity da attributi', entityUid);
            return;
        }

        // Calcola il tile target in base all'azione
        let targetI = currentI;
        let targetJ = currentJ;
        if (action === 'up') {
            targetI--;
        } else if (action === 'down') {
            targetI++;
        } else if (action === 'left') {
            targetJ--;
        } else if (action === 'right') {
            targetJ++;
        } else {
            console.error('[Movement] Azione non valida:', action);
            return;
        }

        let wsUrl = '__gateway_base__' + port;
        
        // Global cache
        window.gameWebSockets = window.gameWebSockets || {};
        let ws = window.gameWebSockets[port];

        const sendCommand = () => {
            ws.send(JSON.stringify({
                command: 'move',
                params: {
                    target_i: targetI,
                    target_j: targetJ,
                    map_detail_id: mapDetailId
                }
            }));
        };

        if (!ws || ws.readyState === WebSocket.CLOSED || ws.readyState === WebSocket.CLOSING) {
            ws = new WebSocket(wsUrl);
            window.gameWebSockets[port] = ws;

            ws.onopen = function() {
                console.log('WS Connected to ' + wsUrl);
                sendCommand();
            };

            ws.onmessage = function(event) {
                let response = JSON.parse(event.data);
                console.log('WS Response:', response);
            };

            ws.onerror = function(error) {
                console.error('WS Error:', error);
            };
        } else {
             if (ws.readyState === WebSocket.OPEN) {
                sendCommand();
            } else if (ws.readyState === WebSocket.CONNECTING) {
                ws.addEventListener('open', sendCommand, { once: true });
            }
        }

    }
    window['__name__']();

</script>
