<script>

    window['__name__'] = function() {

        let action = '__action__';
        let entityUid = '__ENTITY_UID__';
        let port = '__port__';
        let mapDetailId = '__MAP_DETAIL_ID__';

        // map_detail_id dal TileDraw dedicato alla posizione
        // (position_tile), aggiornato a ogni step del movimento.
        let positionTileUid = entityUid + '_position_tile';
        let positionTileObj = (typeof objects !== 'undefined') ? objects[positionTileUid] : null;
        let positionAttrs = (positionTileObj && positionTileObj.attributes) ? positionTileObj.attributes : {};
        if (positionAttrs.map_detail_id) {
            mapDetailId = positionAttrs.map_detail_id;
        }

        if (!port) {
            console.error('WebSocket port not found for this entity');
            return;
        }

        // Delta della casella in base all'azione freccia
        const deltas = {
            up:    { di: -1, dj: 0 },
            down:  { di: 1,  dj: 0 },
            left:  { di: 0,  dj: -1 },
            right: { di: 0,  dj: 1 }
        };
        const delta = deltas[action];
        if (!delta) {
            console.error('[Movement] Azione non valida:', action);
            return;
        }

        let wsUrl = '__gateway_base__' + port;

        // Global cache
        window.gameWebSockets = window.gameWebSockets || {};
        let ws = window.gameWebSockets[port];

        const sendMove = (i, j) => {
            ws.send(JSON.stringify({
                command: 'move',
                params: {
                    target_i: i,
                    target_j: j,
                    map_detail_id: mapDetailId
                }
            }));
        };

        // Risolve i/j correnti chiedendoli al container entity via WS
        // (comando 'get_position': usa la posizione locale autorevole
        // localCurrentTileI/J, non gli attributi del frontend) e poi invia
        // il movimento verso la casella adiacente nella direzione premuta.
        const requestPositionAndMove = () => {
            const onMessage = (event) => {
                let response;
                try {
                    response = JSON.parse(event.data);
                } catch (e) {
                    return;
                }
                // Ignora le risposte che non contengono la posizione
                // (es. risultati di 'move' o altri comandi)
                if (!response || !response.position) {
                    return;
                }
                ws.removeEventListener('message', onMessage);

                const currentI = Number(response.position.i);
                const currentJ = Number(response.position.j);
                if (!Number.isFinite(currentI) || !Number.isFinite(currentJ)) {
                    console.error('[Movement] Posizione non valida ricevuta:', response);
                    return;
                }

                console.log('[Movement] Posizione corrente:', currentI, currentJ, '→ target:', currentI + delta.di, currentJ + delta.dj);
                sendMove(currentI + delta.di, currentJ + delta.dj);
            };

            ws.addEventListener('message', onMessage);
            ws.send(JSON.stringify({ command: 'get_position' }));
        };

        if (!ws || ws.readyState === WebSocket.CLOSED || ws.readyState === WebSocket.CLOSING) {
            ws = new WebSocket(wsUrl);
            window.gameWebSockets[port] = ws;

            ws.onopen = function() {
                console.log('WS Connected to ' + wsUrl);
                requestPositionAndMove();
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
                requestPositionAndMove();
            } else if (ws.readyState === WebSocket.CONNECTING) {
                ws.addEventListener('open', requestPositionAndMove, { once: true });
            }
        }

    }
    window['__name__']();

</script>
