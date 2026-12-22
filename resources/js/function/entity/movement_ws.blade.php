<script>

    window['__name__'] = function() {

        let action = '__action__';
        let entityUid = '__ENTITY_UID__';
        let mapDetailId = '__MAP_DETAIL_ID__';
        let port = '__port__';
        
        if (!port) {
            console.error('WebSocket port not found for this entity');
            return;
        }

        // Legge la posizione corrente dal testo del pannello entity
        // ("I: x - J: y"), aggiornato a ogni step del movimento
        let currentI = null;
        let currentJ = null;
        let textObj = (typeof objects !== 'undefined') ? objects[entityUid + '_text_row_2'] : null;
        if (textObj && textObj.text) {
            let match = String(textObj.text).match(/I:\s*(-?\d+)\s*-\s*J:\s*(-?\d+)/);
            if (match) {
                currentI = parseInt(match[1], 10);
                currentJ = parseInt(match[2], 10);
            }
        }

        if (currentI === null || currentJ === null) {
            console.error('[Movement] Impossibile leggere posizione corrente entity da', entityUid + '_text_row_2');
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
