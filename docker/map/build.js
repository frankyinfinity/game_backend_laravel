// build.js
// Costruzione della mappa: chiama l'API build_map del backend, ottiene gli
// items e li invia al frontend tramite Pusher (Reverb), come gli altri container.

const http = require('http');
const Pusher = require('pusher');

function resolveReverbHost(rawHost) {
  if (!rawHost) return '127.0.0.1';
  if (rawHost === 'localhost') return '127.0.0.1';
  return rawHost;
}

function createPusher() {
  const reverbHost = resolveReverbHost(process.env.REVERB_HOST || 'localhost');
  const reverbPort = process.env.REVERB_PORT || '8081';
  const reverbScheme = process.env.REVERB_SCHEME || 'http';

  return new Pusher({
    appId: process.env.REVERB_APP_ID || 'game',
    key: process.env.REVERB_APP_KEY || 'game-key',
    secret: process.env.REVERB_APP_SECRET || 'game-secret',
    host: reverbHost,
    port: reverbPort,
    scheme: reverbScheme,
    useTLS: reverbScheme === 'https',
  });
}

function callBuildMapApi(context) {
  return new Promise((resolve, reject) => {
    const postData = JSON.stringify({ player_id: context.playerId });
    const options = {
      hostname: new URL(context.backendUrl).hostname,
      port: new URL(context.backendUrl).port || 80,
      path: '/api/auth/game/build_map',
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Content-Length': Buffer.byteLength(postData),
        'Accept': 'application/json',
        'Cookie': context.sessionCookie,
        'X-XSRF-TOKEN': context.xsrfToken,
      },
    };

    const req = http.request(options, (res) => {
      let data = '';
      res.on('data', (chunk) => { data += chunk; });
      res.on('end', () => {
        try {
          const response = data ? JSON.parse(data) : {};
          resolve(response);
        } catch (error) {
          reject(new Error(`build_map invalid JSON response: ${error.message}`));
        }
      });
    });

    req.on('error', (error) => {
      reject(new Error(`build_map request error: ${error.message}`));
    });

    req.write(postData);
    req.end();
  });
}

// Reverb/Pusher ha un limite per messaggio (max_message_size /
// max_request_size in config/reverb.php, in .env ora 800000). La mappa produce
// centinaia di items, quindi li spezziamo in più eventi draw_interface ciascuno
// sotto il limite. Il frontend ha una coda (drawEventQueue) che li processa in ordine.
const PUSHER_SAFE_BYTES = 400000;

function chunkItemsBySize(items, maxBytes) {
  const chunks = [];
  let current = [];
  let currentSize = 0;
  // overhead approssimativo dell'involucro evento (type/request_id/player_id)
  const envelopeOverhead = 120;

  for (const item of items) {
    const itemSize = JSON.stringify(item).length + 1; // +1 per la virgola
    if (current.length > 0 && envelopeOverhead + currentSize + itemSize > maxBytes) {
      chunks.push(current);
      current = [];
      currentSize = 0;
    }
    current.push(item);
    currentSize += itemSize;
  }

  if (current.length > 0) {
    chunks.push(current);
  }

  return chunks;
}

async function buildMap(context) {
  console.log('[Map] buildMap: build');

  const response = await callBuildMapApi(context);

  if (!response || !response.success) {
    throw new Error(`build_map failed: ${response && response.message ? response.message : 'unknown error'}`);
  }

  const items = Array.isArray(response.items) ? response.items : [];
  const playerId = response.player_id || context.playerId;
  const requestId = 'build_map_' + Date.now();

  const pusher = createPusher();
  const channelName = 'player_' + playerId + '_channel';
  const chunks = chunkItemsBySize(items, PUSHER_SAFE_BYTES);

  console.log(`[Map] buildMap: pusher (${items.length} items in ${chunks.length} chunk)`);

  for (let i = 0; i < chunks.length; i++) {
    await pusher.trigger(channelName, 'draw_interface', {
      type: 'draw_interface',
      request_id: requestId + '_' + i,
      player_id: playerId,
      items: chunks[i],
    });
  }
}

module.exports = { buildMap };
