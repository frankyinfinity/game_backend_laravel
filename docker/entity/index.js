// entity.js

const http = require('http');
const WebSocket = require('ws');
const Pusher = require('pusher');
const fs = require('fs');

// Global error handler to prevent container crash
process.on('uncaughtException', (error) => {
  console.error(`[Entity ${entityUid || 'unknown'}] UNCAUGHT EXCEPTION: ${error.message}`);
  console.error(error.stack);
});

process.on('unhandledRejection', (reason, promise) => {
  console.error(`[Entity ${entityUid || 'unknown'}] UNHANDLED REJECTION: ${reason}`);
});

// Leggi i parametri dalle variabili d'ambiente
const entityUid = process.env.ENTITY_UID;
const entityTileI = process.env.ENTITY_TILE_I;
const entityTileJ = process.env.ENTITY_TILE_J;
const backendUrl = process.env.BACKEND_URL;
const apiUserEmail = process.env.API_USER_EMAIL;
const apiUserPassword = process.env.API_USER_PASSWORD;
const wsPort = process.env.WS_PORT || 8080;
const playerId = process.env.ENTITY_PLAYER_ID || process.env.PLAYER_ID || 0;

// Detect if running inside Docker; if so, 'localhost' cannot reach the host.
function isRunningInDocker() {
  try {
    return fs.existsSync('/.dockerenv') || fs.readFileSync('/proc/1/cgroup', 'utf8').includes('docker');
  } catch (_) {
    return false;
  }
}

function resolveReverbHost(rawHost) {
  // I container girano con --network host (vedi DockerContainerService):
  // condividono la rete della VM, quindi 127.0.0.1 del container È il loopback
  // della VM stessa. I servizi host (backend :8085, Reverb :8081) sono esposti
  // sulla VM proprio tramite loopback con i tunnel invertiti di start.bat
  // (ssh -R 8085/8081:127.0.0.1:...). "host.docker.internal" invece risolve
  // al gateway del bridge Docker (172.17.x.x) dove i tunnel NON ascoltano.
  // 127.0.0.1 è l'IP esplicito di loopback: viene sempre rispettato.
  if (isRunningInDocker() && (rawHost === 'localhost' || rawHost === '0.0.0.0')) {
    const resolved = process.env.DOCKER_HOST_IP || '127.0.0.1';
    console.log(`[Entity ${entityUid}] Docker detected: remapping REVERB_HOST "${rawHost}" → "${resolved}"`);
    return resolved;
  }
  return rawHost;
}

// Configurazione Pusher (stesso pattern del container alert)
const reverbHost = resolveReverbHost(process.env.REVERB_HOST || 'localhost');
const reverbPort = process.env.REVERB_PORT || '8081';
const reverbScheme = process.env.REVERB_SCHEME || 'http';

const pusher = new Pusher({
  appId: process.env.REVERB_APP_ID || 'game',
  key: process.env.REVERB_APP_KEY || 'game-key',
  secret: process.env.REVERB_APP_SECRET || 'game-secret',
  host: reverbHost,
  port: reverbPort,
  scheme: reverbScheme,
  useTLS: reverbScheme === 'https',
});

const GENES_WAIT_SECONDS = 30;
const CHIMICAL_WAIT_SECONDS = 30;
const POSITION_WAIT_SECONDS = 10;
const DEGRADATION_WAIT_SECONDS = 60;

// Timeout/ritardo per le richieste di dati al map container (array walkable e
// coordinate pixel dei tile); sovrascrivibili via env, es. nei test
const WALKABLE_RESPONSE_TIMEOUT_MS = parseInt(process.env.WALKABLE_RESPONSE_TIMEOUT_MS || '5000', 10);
const WALKABLE_RETRY_DELAY_MS = parseInt(process.env.WALKABLE_RETRY_DELAY_MS || '1000', 10);

// Timeout delle chiamate API al backend: evita che una richiesta bloccata
// fermi la coda FIFO (per nome) su cui e instradata la chiamata.
const API_REQUEST_TIMEOUT_MS = parseInt(process.env.API_REQUEST_TIMEOUT_MS || '60000', 10);

// Geometria della mappa e scroll group (allineati a Helper::TILE_SIZE,
// Helper::MAP_START_X/Y e Helper::MAP_SCROLL_GROUP_MAIN del backend).
// Servono per posizionare path ed entity quando le coordinate dei tile non sono
// disponibili e per far scorrere il path insieme alla mappa.
const TILE_SIZE = parseInt(process.env.TILE_SIZE || '40', 10);
const MAP_START_X = parseInt(process.env.MAP_START_X || '0', 10);
const MAP_START_Y = parseInt(process.env.MAP_START_Y || '80', 10);
const MAP_SCROLL_GROUP = process.env.MAP_SCROLL_GROUP || 'map_main';
const PATH_Z_INDEX = parseInt(process.env.PATH_Z_INDEX || '9000', 10);
// L'entity deve stare sopra i tile e il path (PATH_Z_INDEX) ma sotto i bottoni
// di navigazione mappa (15000) e le modali (20000). Stesso valore usato in
// EntityDraw (backend Laravel) quando l'entity viene disegnata la prima volta.
const ENTITY_Z_INDEX = parseInt(process.env.ENTITY_Z_INDEX || '9500', 10);

// Queue per serializzare le chiamate API e evitare socket hang up
const apiQueues = {}; // { [queueName]: { queue: Array, inProgress: boolean } }
const DEFAULT_QUEUE = 'default';
const ATTACK_QUEUE = 'attack';
const MOVEMENT_QUEUE = 'movement';

// ensureApiQueue crea su richiesta una coda FIFO single-flight, identificata
// per nome. Ogni coda ha il suo proprio flag in-flight, quindi le chiamate
// di una coda non bloccano mai quelle di un'altra: le richieste periodiche
// di background (coda 'default') non attendono piu le chiamate di attacco
// (coda 'attack') o la persistenza della posizione di movimento (coda
// 'movement'). Questo rimuove il collo di bottiglia per cui attacco e
// movimento venivano bloccati dalle chiamate periodiche.
function ensureApiQueue(queueName) {
  if (!apiQueues[queueName]) {
    apiQueues[queueName] = { queue: [], inProgress: false };
  }
  return apiQueues[queueName];
}

// processApiQueue scorre la coda NOMINATA: le chiamate della stessa coda
// sono serializzate (evita socket hang up), ma le code sono indipendenti.
function processApiQueue(queueName = DEFAULT_QUEUE) {
  const q = apiQueues[queueName];
  if (!q || q.inProgress || q.queue.length === 0) return;

  const nextCall = q.queue.shift();
  q.inProgress = true;

  const callback = nextCall.callback;
  nextCall.fn(() => {
    q.inProgress = false;
    if (callback) callback();
    processApiQueue(queueName);
  });
}

// enqueueApiCallToQueue instrada una chiamata API verso una coda NOMINATA.
function enqueueApiCallToQueue(queueName, fn, callback) {
  const q = ensureApiQueue(queueName);
  q.queue.push({ fn, callback });
  processApiQueue(queueName);
}

// Stile legacy (nessun nome di coda) -> coda 'default'. Tutti i chiamatori
// esistenti (polling periodico, login, divisione, persistenza posizione)
// continuano a usare enqueueApiCall e vengono instradati alla coda 'default'.
function enqueueApiCall(fn, callback) {
  enqueueApiCallToQueue(DEFAULT_QUEUE, fn, callback);
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

// Variabili per tracciare la posizione attuale e i geni
let currentTileI = entityTileI;
let currentTileJ = entityTileJ;
let currentGenes = {};
let currentChimicalElements = {};

// Variabili per tracciare la posizione attuale in locale (aggiornate dopo ogni movimento)
let localCurrentTileI = null;
let localCurrentTileJ = null;
let isPositionInitialized = false;

// Variabile per tracciare l'ultimo requestId del path disegnato (per poterlo cancellare)
let lastPathRequestId = null;

// Configurazione per connettersi al container map tramite ws-gateway
// IMPORTANTE: i container girano con --network host => niente DNS Docker,
// i nomi ("ws-gateway", "map") NON risolvono → va usato 127.0.0.1.
const wsGatewayHost = process.env.WS_GATEWAY_HOST || '127.0.0.1';
const wsGatewayPort = process.env.WS_GATEWAY_PORT || 9001;
const mapWsPort = process.env.MAP_WS_PORT || 8080;

// Configurazione per connessione diretta al map (fallback)
const mapDirectHost = process.env.MAP_DIRECT_HOST || '127.0.0.1';
const mapDirectPort = process.env.MAP_DIRECT_PORT || 8080;

// function to handle login and session
let sessionCookie = null;
let xsrfToken = null;

function parseCookies(response) {
  const list = {};
  const rc = response.headers['set-cookie'];

  rc && rc.forEach(function (cookie) {
    const parts = cookie.split(';');
    const pair = parts[0].split('=');
    list[pair[0].trim()] = decodeURIComponent(pair[1]);
  });
  return list;
}

function getCookiesFromHeader(response) {
  return response.headers['set-cookie'] || [];
}

function updateSession(response) {
  const cookies = getCookiesFromHeader(response);
  if (cookies.length > 0) {
    // Simple cookie jar: just join all set-cookie headers
    sessionCookie = cookies.map(c => c.split(';')[0]).join('; ');

    // Extract XSRF-TOKEN if present
    const parsed = parseCookies(response);
    if (parsed['XSRF-TOKEN']) {
      xsrfToken = parsed['XSRF-TOKEN'];
    }
  }
}

// ========== Gestione sessione con auto-retry ==========
// Il login parte al boot e, se il backend o il tunnel SSH non è ancora
// raggiungibile, viene riprovato con backoff finché non riesce: il container
// si auto-ripara quando l'infrastruttura torna su.
let loginInProgress = false;
let loginAttempts = 0;
let loginRetryTimer = null;
let cyclesStarted = false;
const loginWaiters = [];

function notifyLoginWaiters() {
  const waiters = loginWaiters.splice(0);
  const ok = !!sessionCookie;
  waiters.forEach((w) => {
    try { w(ok); } catch (e) { /* ignore */ }
  });
}

function startCyclesOnce() {
  if (cyclesStarted) return;
  cyclesStarted = true;
  scheduleNextCycle();
  scheduleGenesFetch();
  scheduleChimicalElementsFetch();
  scheduleEntityDegradationCheck();
}

// Ripristina la sessione se il backend risponde 401/419 (sessione scaduta).
function handleAuthFailure(res, context) {
  if (res && (res.statusCode === 401 || res.statusCode === 419)) {
    console.error(`[Entity ${entityUid}] ${context}: session expired/unauthorized, re-logging in...`);
    sessionCookie = null;
    xsrfToken = null;
    performLogin();
    return true;
  }
  return false;
}

// Aspetta che la sessione sia disponibile (attivando il login se manca).
// Se entro timeoutMs non c'è ancora sessione, invoca callback(false).
function ensureSession(callback, timeoutMs = 8000) {
  if (sessionCookie) {
    if (callback) callback(true);
    return;
  }

  let settled = false;
  const timeoutTimer = setTimeout(() => {
    if (settled) return;
    settled = true;
    const idx = loginWaiters.indexOf(handler);
    if (idx >= 0) loginWaiters.splice(idx, 1);
    if (callback) callback(!!sessionCookie);
  }, timeoutMs);

  const handler = (ok) => {
    if (settled) return;
    settled = true;
    clearTimeout(timeoutTimer);
    if (callback) callback(ok);
  };

  loginWaiters.push(handler);
  performLogin();
}

function performLogin() {
  if (loginInProgress) return;
  if (sessionCookie) {
    notifyLoginWaiters();
    return;
  }

  loginInProgress = true;
  loginAttempts++;

  const finishLogin = (success) => {
    loginInProgress = false;

    if (success) {
      loginAttempts = 0;
      startCyclesOnce();
      console.log(`[Entity ${entityUid}] Login successful (session ready)`);
      notifyLoginWaiters();
    } else {
      // Backoff esponenziale (2s → max 30s), retry all'infinito per auto-riparazione.
      // NON notificare i loginWaiters: devono rimanere in attesa del retry.
      // Il timeout di ensureSession (8s) li liberà comunque se il login impiega troppo tempo.
      const delay = Math.min(30000, 2000 * Math.pow(2, Math.min(loginAttempts - 1, 5)));
      console.error(`[Entity ${entityUid}] Login failed (attempt ${loginAttempts}), retrying in ${Math.round(delay / 1000)}s...`);
      if (loginRetryTimer) clearTimeout(loginRetryTimer);
      loginRetryTimer = setTimeout(() => performLogin(), delay);
    }
  };

  // Step 1: GET /login → cookie e CSRF token
  const optionsGet = {
    hostname: new URL(backendUrl).hostname,
    port: new URL(backendUrl).port || 80,
    path: '/login',
    method: 'GET',
  };

  const reqGet = http.request(optionsGet, (res) => {
    updateSession(res);

    const postData = new URLSearchParams({
      'email': apiUserEmail,
      'password': apiUserPassword,
    }).toString();

    // Step 2: POST /login
    const optionsPost = {
      hostname: new URL(backendUrl).hostname,
      port: new URL(backendUrl).port || 80,
      path: '/login',
      method: 'POST',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded',
        'Content-Length': Buffer.byteLength(postData),
        'Cookie': sessionCookie,
        'X-XSRF-TOKEN': xsrfToken
      }
    };

    const reqPost = http.request(optionsPost, (resPost) => {
      updateSession(resPost);

      if (resPost.statusCode === 302 || resPost.statusCode === 200 || resPost.statusCode === 204) {
        finishLogin(true);
      } else {
        console.error(`Login failed with status: ${resPost.statusCode}`);
        resPost.on('data', (d) => console.error(d.toString()));
        finishLogin(false);
      }
    });

    reqPost.on('error', (e) => {
      console.error(`Login POST error: ${e.message}`);
      finishLogin(false);
    });
    reqPost.write(postData);
    reqPost.end();
  });

  reqGet.on('error', (e) => {
    console.error(`Initial GET error: ${e.message}`);
    finishLogin(false);
  });
  reqGet.end();
}

function fetchCurrentPosition() {
  if (!sessionCookie) {
    scheduleNextCycle(); // Riprogramma il prossimo ciclo anche se non c'è la sessione
    return;
  }

  enqueueApiCall((done) => {
    const path = `/entities/position?uid=${entityUid}`;

    const options = {
      hostname: new URL(backendUrl).hostname,
      port: new URL(backendUrl).port || 80,
      path: path,
      method: 'GET',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'Cookie': sessionCookie
      },
    };

    const req = http.request(options, (res) => {
      let data = '';

      res.on('data', (chunk) => {
        data += chunk;
      });

      res.on('end', () => {
        try {
          const response = JSON.parse(data);
          if (response.success) {
            currentTileI = response.tile_i;
            currentTileJ = response.tile_j;
          } else {
            console.error(`Status ${res.statusCode}: ${response.message || 'Unknown error'}`);
          }
        } catch (error) {
          if (handleAuthFailure(res, 'fetchCurrentPosition')) {
            // Sessione scaduta → il re-login è stato avviato
          } else {
            console.error(`Error parsing response: ${error.message}. Status: ${res.statusCode}`);
          }
        }
        scheduleNextCycle();
        done();
      });
    });

    req.on('error', (error) => {
      console.error(`Error fetching position: ${error.message}`);
      scheduleNextCycle();
      done();
    });

    req.end();
  });
}

function fetchCurrentPositionFromApi(callback) {
  console.log(`[Entity ${entityUid}] fetchCurrentPositionFromApi called`);
  enqueueApiCall((done) => {
    const path = '/api/auth/game/entity/get_position';
    const postData = JSON.stringify({ entity_uid: entityUid });

    console.log(`[Entity ${entityUid}] Fetching position from ${path} with data: ${postData}`);

    const options = {
      hostname: new URL(backendUrl).hostname,
      port: new URL(backendUrl).port || 80,
      path: path,
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Content-Length': Buffer.byteLength(postData),
        'Accept': 'application/json',
        'Cookie': sessionCookie,
        'X-XSRF-TOKEN': xsrfToken
      },
    };

    const req = http.request(options, (res) => {
      let data = '';
      res.on('data', (chunk) => { data += chunk; });
      res.on('end', () => {
        console.log(`[Entity ${entityUid}] Position API response status: ${res.statusCode}`);
        let response = null;
        let success = false;
        try {
          response = JSON.parse(data);
          if (response && response.success) {
            currentTileI = response.tile_i;
            currentTileJ = response.tile_j;
            success = true;
            console.log(`[Entity ${entityUid}] Position fetched: (${currentTileI}, ${currentTileJ})`);
          } else {
            console.error(`[Entity ${entityUid}] Position API failed: ${response ? response.message : 'Unknown error'}`);
          }
        } catch (error) {
          if (handleAuthFailure(res, 'fetchCurrentPositionFromApi')) {
            // Sessione scaduta → il re-login è stato avviato
          } else {
            console.error(`[Entity ${entityUid}] Error parsing response: ${error.message}. Status: ${res.statusCode}`);
          }
        }
        callback({ success: success, tile_i: currentTileI, tile_j: currentTileJ });
        done();
      });
    });

    req.on('error', (error) => {
      console.error(`[Entity ${entityUid}] Error fetching position: ${error.message}`);
      callback({ success: false, error: error.message });
      done();
    });

    req.setTimeout(API_REQUEST_TIMEOUT_MS, () => {
      req.destroy(new Error(`timeout after ${API_REQUEST_TIMEOUT_MS}ms`));
    });

    req.write(postData);
    req.end();
  });
}

function fetchCurrentGenes() {
  if (!sessionCookie) return;

  enqueueApiCall((done) => {
    const path = `/entities/genes?uid=${entityUid}`;

    const options = {
      hostname: new URL(backendUrl).hostname,
      port: new URL(backendUrl).port || 80,
      path: path,
      method: 'GET',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'Cookie': sessionCookie
      },
    };

    const req = http.request(options, (res) => {
      let data = '';
      res.on('data', (chunk) => { data += chunk; });
      res.on('end', () => {
        try {
          const response = JSON.parse(data);
          if (response.success) {
            currentGenes = response.genes;
          } else if (handleAuthFailure(res, 'fetchCurrentGenes')) {
            // re-login avviato
          }
        } catch (error) {
          console.error(`[Entity ${entityUid}] Error parsing gene values: ${error.message}`);
        }
        done();
      });
    });

    req.on('error', (error) => {
      console.error(`[Entity ${entityUid}] Error fetching genes: ${error.message}`);
      done();
    });

    req.end();
  });
}

function fetchCurrentChimicalElements() {
  if (!sessionCookie) return;

  enqueueApiCall((done) => {
    const path = `/entities/chimical-elements?uid=${entityUid}`;

    const options = {
      hostname: new URL(backendUrl).hostname,
      port: new URL(backendUrl).port || 80,
      path: path,
      method: 'GET',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'Cookie': sessionCookie
      },
    };

    const req = http.request(options, (res) => {
      let data = '';
      res.on('data', (chunk) => { data += chunk; });
      res.on('end', () => {
        try {
          const response = JSON.parse(data);
          if (response.success) {
            currentChimicalElements = response.chimical_elements;
          } else if (handleAuthFailure(res, 'fetchCurrentChimicalElements')) {
            // re-login avviato
          }
        } catch (error) {
          console.error(`[Entity ${entityUid}] Error parsing chimical elements: ${error.message}`);
        }
        done();
      });
    });

    req.on('error', (error) => {
      console.error(`[Entity ${entityUid}] Error fetching chimical elements: ${error.message}`);
      done();
    });

    req.end();
  });
}


// Timer per i geni (separato)
let genesTimer = null;
function scheduleGenesFetch() {
  if (genesTimer) clearTimeout(genesTimer);
  genesTimer = setTimeout(() => {
    fetchCurrentGenes();
    scheduleGenesFetch();
  }, GENES_WAIT_SECONDS * 1000);
}

// Timer per gli elementi chimici (separato)
let chimicalElementsTimer = null;
function scheduleChimicalElementsFetch() {
  if (chimicalElementsTimer) clearTimeout(chimicalElementsTimer);
  chimicalElementsTimer = setTimeout(() => {
    fetchCurrentChimicalElements();
    scheduleChimicalElementsFetch();
  }, CHIMICAL_WAIT_SECONDS * 1000);
}

// Timer per la degradazione
let degradationTimer = null;
function scheduleEntityDegradationCheck() {
  if (degradationTimer) clearTimeout(degradationTimer);
  degradationTimer = setTimeout(() => {
    checkEntityDegradation();
    scheduleEntityDegradationCheck();
  }, DEGRADATION_WAIT_SECONDS * 1000);
}

function checkEntityDegradation() {
  if (!sessionCookie) return;

  enqueueApiCall((done) => {
    const path = '/api/auth/game/entity/check_degradation';
    const postData = JSON.stringify({ entity_uid: entityUid });

    const options = {
      hostname: new URL(backendUrl).hostname,
      port: new URL(backendUrl).port || 80,
      path: path,
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Content-Length': Buffer.byteLength(postData),
        'Accept': 'application/json',
        'Cookie': sessionCookie,
        'X-XSRF-TOKEN': xsrfToken
      },
    };

    const req = http.request(options, (res) => {
      let data = '';
      res.on('data', (chunk) => { data += chunk; });
      res.on('end', () => {
        try {
          const response = JSON.parse(data);
          if (!response.success) {
            if (handleAuthFailure(res, 'checkEntityDegradation')) {
              // re-login avviato
            } else {
              console.error('[Entity ' + entityUid + '] Entity degradation check failed: ' + (response.message || 'Unknown error'));
            }
          }
        } catch (error) {
          console.error('[Entity ' + entityUid + '] Error parsing entity degradation response: ' + error.message);
        }
        done();
      });
    });

    req.on('error', (error) => {
      console.error('[Entity ' + entityUid + '] Error calling entity degradation API: ' + error.message);
      done();
    });

    req.write(postData);
    req.end();
  });
}

// Invia la richiesta di divisione al backend (POST /api/auth/game/entity/division).
// Per ora il backend si limita a tracciare la chiamata con Log::info; la risposta
// viene inoltrata al chiamante WebSocket. La chiamata è serializzata dalla
// coda 'default' (come le altre richieste di background) e attende la sessione se manca.
function triggerDivision(targetEntityUid, callback) {
  const run = () => {
    enqueueApiCall((done) => {
      // Guardia contro doppie risoluzioni (es. timeout + errore): la coda
      // viene sbloccata e il callback chiamato una sola volta
      let settled = false;
      const settle = (result) => {
        if (settled) {
          return;
        }
        settled = true;
        done();
        if (callback) callback(result);
      };

      const payload = JSON.stringify({ entity_uid: targetEntityUid });

      const options = {
        hostname: new URL(backendUrl).hostname,
        port: new URL(backendUrl).port || 80,
        path: '/api/auth/game/entity/division',
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Content-Length': Buffer.byteLength(payload),
          'Accept': 'application/json',
          'Cookie': sessionCookie,
          'X-XSRF-TOKEN': xsrfToken
        },
      };

      const req = http.request(options, (res) => {
        let data = '';
        res.on('data', (chunk) => { data += chunk; });
        res.on('end', () => {
          try {
            const response = JSON.parse(data);
            if (response.success) {
              console.log(`[Entity ${entityUid}] Division API ok: ${response.message || 'success'}`);
              settle({ success: true, entity_uid: targetEntityUid, message: response.message || 'success', items: Array.isArray(response.items) ? response.items : [] });
            } else if (handleAuthFailure(res, 'triggerDivision')) {
              // Sessione scaduta → re-login avviato
              settle({ success: false, error: 'Sessione scaduta, riprovare' });
            } else {
              console.error(`[Entity ${entityUid}] Division API failed (status ${res.statusCode}): ${response.message || 'Unknown error'}`);
              settle({ success: false, error: response.message || 'Division API failed', status: res.statusCode });
            }
          } catch (error) {
            if (handleAuthFailure(res, 'triggerDivision')) {
              settle({ success: false, error: 'Sessione scaduta, riprovare' });
            } else {
              console.error(`[Entity ${entityUid}] Error parsing division response: ${error.message}. Status: ${res.statusCode}`);
              settle({ success: false, error: error.message });
            }
          }
        });
      });

      req.on('error', (error) => {
        console.error(`[Entity ${entityUid}] Error calling division API: ${error.message}`);
        settle({ success: false, error: error.message });
      });

      // Se il backend non risponde, non bloccare la coda delle API
      req.setTimeout(API_REQUEST_TIMEOUT_MS, () => {
        req.destroy(new Error(`timeout after ${API_REQUEST_TIMEOUT_MS}ms`));
      });

      req.write(payload);
      req.end();
    });
  };

  if (!sessionCookie) {
    // Sessione non ancora pronta: aspetta (attivando il login) prima di
    // rinunciare, stesso pattern di performMovement.
    ensureSession((ok) => {
      if (!ok || !sessionCookie) {
        if (callback) callback({ success: false, error: 'No session cookie (login non riuscito)' });
        return;
      }
      run();
    }, 10000);
    return;
  }

  run();
}

// Funzione per programmare il prossimo ciclo (solo position)
function scheduleNextCycle() {
  setTimeout(() => {
    fetchCurrentPosition();
  }, POSITION_WAIT_SECONDS * 1000);
}

// Funzione per eseguire l'attacco a un elemento
// Costruisce l'array items e lo invia tramite pusher
// Flusso: 1) movement verso tile accanto al target, 2) objectcode con API call, 3) movement ritorno
function performAttack(entityUid, elementUid, callback) {
  console.log(`[Entity ${entityUid}] performAttack called with elementUid: ${elementUid}, sessionCookie: ${!!sessionCookie}`);

  if (!sessionCookie) {
    console.log(`[Entity ${entityUid}] No session cookie, ensuring session...`);
    ensureSession((ok) => {
      if (!ok || !sessionCookie) {
        console.error(`[Entity ${entityUid}] Session ensure failed`);
        if (callback) callback({ success: false, error: 'No session cookie' });
        return;
      }
      console.log(`[Entity ${entityUid}] Session ensured, retrying performAttack`);
      performAttack(entityUid, elementUid, callback);
    }, 10000);
    return;
  }

  // Prima ottieni la posizione corrente dell'entity
  const getCurrentPos = () => {
    if (isPositionInitialized && localCurrentTileI !== null && localCurrentTileJ !== null) {
      return { i: localCurrentTileI, j: localCurrentTileJ };
    }
    return null;
  };

  const startPos = getCurrentPos();
  console.log(`[Entity ${entityUid}] Current position: ${startPos ? `(${startPos.i}, ${startPos.j})` : 'null'}, isPositionInitialized: ${isPositionInitialized}`);

  if (!startPos) {
    console.log(`[Entity ${entityUid}] Fetching current position from API...`);
    fetchCurrentPositionFromApi((result) => {
      if (result.success) {
        localCurrentTileI = result.tile_i;
        localCurrentTileJ = result.tile_j;
        isPositionInitialized = true;
        console.log(`[Entity ${entityUid}] Position fetched: (${result.tile_i}, ${result.tile_j})`);
        buildAttackItems(result.tile_i, result.tile_j, elementUid, callback);
      } else {
        console.error(`[Entity ${entityUid}] Failed to get current position: ${result.error}`);
        callback({ success: false, error: 'Failed to get current position' });
      }
    });
    return;
  }

  buildAttackItems(startPos.i, startPos.j, elementUid, callback);
}

function buildAttackItems(startI, startJ, elementUid, callback) {
  console.log(`[Entity ${entityUid}] buildAttackItems called from (${startI}, ${startJ}) to element ${elementUid}`);

  try {
    // Chiama l'API getPosition per ottenere la posizione dell'elemento
    fetchElementPositionFromApi(elementUid, (positionResult) => {
      if (!positionResult.success) {
        console.error(`[Entity ${entityUid}] fetchElementPositionFromApi failed: ${positionResult.error}`);
        callback({ success: false, error: 'Failed to get element position' });
        return;
      }

      const elementTileI = positionResult.tile_i;
      const elementTileJ = positionResult.tile_j;

      console.log(`[Entity ${entityUid}] Element position: (${elementTileI}, ${elementTileJ})`);

      // Ottieni walkable e tile coordinates
      getWalkableFromMap((walkableResult) => {
        if (!walkableResult.success) {
          console.error(`[Entity ${entityUid}] getWalkableFromMap failed: ${walkableResult.error}`);
          callback({ success: false, error: 'Failed to get walkable array' });
          return;
        }

        getTileCoordinatesFromMap((coordinatesResult) => {
          let tileCoordinates = null;
          if (coordinatesResult.success) {
            tileCoordinates = coordinatesResult.tile_coordinates;
          }

          // Trova un tile adiacente all'elemento che è walkable
          const directions = [
            { di: -1, dj: 0 },
            { di: 1, dj: 0 },
            { di: 0, dj: -1 },
            { di: 0, dj: 1 },
          ];

          let targetI = startI;
          let targetJ = startJ;

          // La matrice walkable include le celle extended: indici = coord grezza - offset
          const wOff = walkableResult.offset || { i: 0, j: 0 };
          for (const dir of directions) {
            const newI = elementTileI + dir.di;
            const newJ = elementTileJ + dir.dj;
            const wi = newI - wOff.i;
            const wj = newJ - wOff.j;

            if (wi >= 0 && wi < walkableResult.dimensions.rows &&
                wj >= 0 && wj < walkableResult.dimensions.cols &&
                walkableResult.tile_walkable[wi][wj]) {
              targetI = newI;
              targetJ = newJ;
              break;
            }
          }

          if (targetI === startI && targetJ === startJ) {
            callback({ success: false, error: 'No adjacent walkable tile found near element' });
            return;
          }

          console.log(`[Entity ${entityUid}] Attack target tile: (${targetI}, ${targetJ})`);

          // Calcola il path verso il tile adiacente all'elemento
          const pathResult = findPathBFS(walkableResult.tile_walkable, startI, startJ, targetI, targetJ);

          if (!pathResult.success) {
            callback({ success: false, error: 'No path to target tile' });
            return;
          }

          // Calcola il path di ritorno
          const returnPathResult = findPathBFS(walkableResult.tile_walkable, targetI, targetJ, startI, startJ);

          if (!returnPathResult.success) {
            callback({ success: false, error: 'No return path' });
            return;
          }

          const requestId = 'attack_' + Date.now() + '_' + Math.floor(Math.random() * 100000);
          const channelName = 'player_' + playerId + '_channel';
          const pathColor = '0xFF0000'; // Rosso per attack
          const pathAttributes = { scroll_group: MAP_SCROLL_GROUP, z_index: PATH_Z_INDEX };

          // 1. Path di andata
          const centers = [getTileCenter(startI, startJ, tileCoordinates)];
          pathResult.path.forEach((step) => {
            centers.push(getTileCenter(step.i, step.j, tileCoordinates));
          });

          const pathItems = [];
          pathItems.push({
            type: 'draw',
            object: {
              uid: `${requestId}_line`,
              type: 'multi_line',
              points: centers.map((center) => ({ x: center.x, y: center.y })),
              color: pathColor,
              thickness: 3,
              attributes: pathAttributes,
            },
          });

          centers.forEach((center, index) => {
            const isStart = index === 0;
            pathItems.push({
              type: 'draw',
              object: {
                uid: `${requestId}_dot_${index}`,
                type: 'circle',
                x: center.x,
                y: center.y,
                radius: isStart ? 8 : 6,
                color: pathColor,
                attributes: pathAttributes,
              },
            });
          });

          // Invia il path di andata via Pusher
          const drawPathPayload = {
            type: 'draw_interface',
            request_id: requestId,
            player_id: playerId,
            items: pathItems,
          };

          console.log(`[Entity ${entityUid}] Sending attack path via Pusher`);
          pusher.trigger(channelName, 'draw_interface', drawPathPayload)
            .then(() => {
              console.log(`[Entity ${entityUid}] Attack path sent successfully`);
            })
            .catch((err) => {
              console.error(`[Entity ${entityUid}] Attack path FAILED: ${err.message}`);
            });

          // 2. Movement verso il target usando moveEntityAlongPath
          moveEntityAlongPath(pathResult.path, startI, startJ, tileCoordinates, () => {
            console.log(`[Entity ${entityUid}] Attack movement to target completed`);

            // Cancella il path di andata
            const clearPathItems = [];
            clearPathItems.push({
              type: 'update',
              uid: `${requestId}_line`,
              attributes: { renderable: false },
            });

            const totalDots = pathResult.path.length + 1;
            for (let i = 0; i < totalDots; i++) {
              clearPathItems.push({
                type: 'update',
                uid: `${requestId}_dot_${i}`,
                attributes: { renderable: false },
              });
            }

            const clearPathPayload = {
              type: 'draw_interface',
              request_id: requestId + '_clear_path',
              player_id: playerId,
              items: clearPathItems,
            };

            pusher.trigger(channelName, 'draw_interface', clearPathPayload)
              .then(() => {
                console.log(`[Entity ${entityUid}] Attack path cleared`);
              })
              .catch((err) => {
                console.error(`[Entity ${entityUid}] Attack path clear FAILED: ${err.message}`);
              });

            // 3. Chiama l'API attack per ottenere la risposta con gli items di cancellazione
            const attackApiStart = Date.now();
            callAttackApi(entityUid, elementUid, (attackResult) => {
              const attackApiTime = Date.now() - attackApiStart;
              console.log(`[Entity ${entityUid}] Attack API response received in ${attackApiTime}ms`);

              // 4. Invia gli items di cancellazione se l'elemento è morto
              if (attackResult.element_died && attackResult.items && attackResult.items.length > 0) {
                console.log(`[Entity ${entityUid}] Sending ${attackResult.items.length} delete items via Pusher`);
                const deletePayload = {
                  type: 'draw_interface',
                  request_id: requestId + '_delete',
                  player_id: playerId,
                  items: attackResult.items,
                };

                pusher.trigger(channelName, 'draw_interface', deletePayload)
                  .then(() => {
                    console.log(`[Entity ${entityUid}] Delete items sent successfully`);
                  })
                  .catch((err) => {
                    console.error(`[Entity ${entityUid}] Delete items FAILED: ${err.message}`);
                });
              }

              // 5. Path di ritorno (stesso path di andata ma al contrario)
              const returnCenters = [];
              returnPathResult.path.forEach((step) => {
                returnCenters.push(getTileCenter(step.i, step.j, tileCoordinates));
              });
              returnCenters.push(getTileCenter(startI, startJ, tileCoordinates));

              const returnPathItems = [];
              returnPathItems.push({
                type: 'draw',
                object: {
                  uid: `${requestId}_return_line`,
                  type: 'multi_line',
                  points: returnCenters.map((center) => ({ x: center.x, y: center.y })),
                  color: pathColor,
                  thickness: 3,
                  attributes: pathAttributes,
                },
              });

              returnCenters.forEach((center, index) => {
                const isLast = index === returnCenters.length - 1;
                returnPathItems.push({
                  type: 'draw',
                  object: {
                    uid: `${requestId}_return_dot_${index}`,
                    type: 'circle',
                    x: center.x,
                    y: center.y,
                    radius: isLast ? 8 : 6,
                    color: pathColor,
                    attributes: pathAttributes,
                  },
                });
              });

              // Invia il path di ritorno via Pusher
              const drawReturnPathPayload = {
                type: 'draw_interface',
                request_id: requestId + '_return',
                player_id: playerId,
                items: returnPathItems,
              };

              console.log(`[Entity ${entityUid}] Sending return path via Pusher`);
              pusher.trigger(channelName, 'draw_interface', drawReturnPathPayload)
                .then(() => {
                  console.log(`[Entity ${entityUid}] Return path sent successfully`);
                })
                .catch((err) => {
                  console.error(`[Entity ${entityUid}] Return path FAILED: ${err.message}`);
                });

              // 6. Movement di ritorno
              moveEntityAlongPath(returnPathResult.path, targetI, targetJ, tileCoordinates, () => {
                console.log(`[Entity ${entityUid}] Attack return movement completed`);

                // 7. Cancella il path di ritorno
                const clearReturnPathItems = [];
                clearReturnPathItems.push({
                  type: 'update',
                  uid: `${requestId}_return_line`,
                  attributes: { renderable: false },
                });

                const totalReturnDots = returnPathResult.path.length + 1;
                for (let i = 0; i < totalReturnDots; i++) {
                  clearReturnPathItems.push({
                    type: 'update',
                    uid: `${requestId}_return_dot_${i}`,
                    attributes: { renderable: false },
                  });
                }

                const clearReturnPathPayload = {
                  type: 'draw_interface',
                  request_id: requestId + '_clear_return',
                  player_id: playerId,
                  items: clearReturnPathItems,
                };

                pusher.trigger(channelName, 'draw_interface', clearReturnPathPayload)
                  .then(() => {
                    console.log(`[Entity ${entityUid}] Return path cleared successfully`);
                    callback({
                      success: true,
                      entity_uid: entityUid,
                      element_uid: elementUid,
                      target_tile: { i: targetI, j: targetJ },
                      path_length: pathResult.path.length,
                      attack_result: attackResult,
                    });
                  })
                  .catch((err) => {
                    console.error(`[Entity ${entityUid}] Return path clear FAILED: ${err.message}`);
                    callback({ success: false, error: 'Pusher failed: ' + err.message });
                });
              });
            });
          });
        });
      });
    });
  } catch (error) {
    console.error(`[Entity ${entityUid}] buildAttackItems error: ${error.message}`);
    callback({ success: false, error: error.message });
  }
}

function fetchElementPositionFromApi(elementUid, callback) {
  enqueueApiCallToQueue(ATTACK_QUEUE, (done) => {
    const path = '/api/auth/game/entity/get_position';
    const postData = JSON.stringify({ element_uid: elementUid });

    console.log(`[Entity ${entityUid}] Fetching element position for ${elementUid} from ${path}`);

    const options = {
      hostname: new URL(backendUrl).hostname,
      port: new URL(backendUrl).port || 80,
      path: path,
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Content-Length': Buffer.byteLength(postData),
        'Accept': 'application/json',
        'Cookie': sessionCookie,
        'X-XSRF-TOKEN': xsrfToken
      },
    };

    const req = http.request(options, (res) => {
      let data = '';
      res.on('data', (chunk) => { data += chunk; });
      res.on('end', () => {
        console.log(`[Entity ${entityUid}] Element position API response status: ${res.statusCode}`);
        let response = null;
        try {
          response = JSON.parse(data);
          if (response && response.success) {
            console.log(`[Entity ${entityUid}] Element position API success: (${response.tile_i}, ${response.tile_j})`);
            callback({ success: true, ...response });
          } else if (handleAuthFailure(res, 'fetchElementPositionFromApi')) {
            callback({ success: false, error: 'Session expired' });
          } else {
            console.error(`[Entity ${entityUid}] Element position API failed: ${response ? response.message : 'Unknown error'}`);
            callback({ success: false, error: response ? response.message : 'Unknown error' });
          }
        } catch (error) {
          if (handleAuthFailure(res, 'fetchElementPositionFromApi')) {
            callback({ success: false, error: 'Session expired' });
          } else {
            console.error(`[Entity ${entityUid}] Error parsing element position response: ${error.message}. Raw data: ${data}`);
            callback({ success: false, error: error.message });
          }
        }
        done();
      });
    });

    req.on('error', (error) => {
      console.error(`[Entity ${entityUid}] Error calling element position API: ${error.message}`);
      callback({ success: false, error: error.message });
      done();
    });

    req.setTimeout(API_REQUEST_TIMEOUT_MS, () => {
      req.destroy(new Error(`timeout after ${API_REQUEST_TIMEOUT_MS}ms`));
    });

    req.write(postData);
    req.end();
  });
}

function callAttackApi(entityUid, elementUid, callback) {
  enqueueApiCallToQueue(ATTACK_QUEUE, (done) => {
    const path = '/api/auth/game/entity/attack_element';
    const postData = JSON.stringify({ 
      entity_uid: entityUid,
      element_uid: elementUid
    });

    const options = {
      hostname: new URL(backendUrl).hostname,
      port: new URL(backendUrl).port || 80,
      path: path,
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Content-Length': Buffer.byteLength(postData),
        'Accept': 'application/json',
        'Cookie': sessionCookie,
        'X-XSRF-TOKEN': xsrfToken
      },
    };

    const req = http.request(options, (res) => {
      let data = '';
      res.on('data', (chunk) => { data += chunk; });
      res.on('end', () => {
        try {
          const response = JSON.parse(data);
          if (response.success) {
            console.log(`[Entity ${entityUid}] Attack API success: damage=${response.damage}, new_health=${response.new_health}`);
            callback({ success: true, ...response });
          } else if (handleAuthFailure(res, 'callAttackApi')) {
            callback({ success: false, error: 'Session expired' });
          } else {
            console.error(`[Entity ${entityUid}] Attack API failed: ${response.message}`);
            callback({ success: false, error: response.message });
          }
        } catch (error) {
          if (handleAuthFailure(res, 'callAttackApi')) {
            callback({ success: false, error: 'Session expired' });
          } else {
            console.error(`[Entity ${entityUid}] Error parsing attack response: ${error.message}`);
            callback({ success: false, error: error.message });
          }
        }
        done();
      });
    });

    req.on('error', (error) => {
      console.error(`[Entity ${entityUid}] Error calling attack API: ${error.message}`);
      callback({ success: false, error: error.message });
      done();
    });

    req.setTimeout(API_REQUEST_TIMEOUT_MS, () => {
      req.destroy(new Error(`timeout after ${API_REQUEST_TIMEOUT_MS}ms`));
    });

    req.write(postData);
    req.end();
  });
}

// ========== CONSUME ==========

// Colore del path del consume: stesso rosso usato dall'attack (0xFF0000).
const CONSUME_PATH_COLOR = '0xFF0000';

// Ritardo (ms) prima di eseguire l'objectcode che applica la ricompensa:
// dà tempo alla cancellazione dell'elemento di essere stata processata.
const CONSUME_REWARD_CODE_SLEEP_MS = 100;

// Uid dei sotto-oggetti che il backend disegna per ogni elemento (immagine,
// pannello, testo, pulsante X di chiusura, bottoni attack/consume). Sono gli
// stessi uid usati come fallback in GameController::consume() e
// GameController::attackElement(): la lista completa arriva da ObjectCache lato
// backend, qui si replica la convenzione di naming (vedi ElementDraw:
// addCloseButton() usa '<uid>_panel_close_button' e '<uid>_panel_close_text')
// per cancellare l'elemento dall'interfaccia.
function buildElementInterfaceUids(elementUid) {
  return [
    elementUid,
    `${elementUid}_panel`,
    `${elementUid}_text_name`,
    `${elementUid}_panel_close_button`,
    `${elementUid}_panel_close_text`,
    `${elementUid}_btn_attack`,
    `${elementUid}_btn_attack_rect`,
    `${elementUid}_btn_attack_text`,
    `${elementUid}_btn_consume`,
    `${elementUid}_btn_consume_rect`,
    `${elementUid}_btn_consume_text`,
  ];
}

// Uid delle barre di progresso dei geni disegnate sopra l'elemento bersaglio.
// Il backend le crea come 'gene_progress_<geneKey>_element_<elementUid>' con i
// suffissi _border/_bar/_text/_range (vedi GameController::attackElement).
// Le chiavi dei geni sono già in currentGenes (fetch aggiornato ogni 30s).
function buildElementGeneProgressUids(elementUid) {
  const uids = [];
  const genes = Array.isArray(currentGenes) ? currentGenes : [];

  genes.forEach((gene) => {
    if (!gene || !gene.key) return;
    const base = `gene_progress_${gene.key}_element_${elementUid}`;
    uids.push(`${base}_border`, `${base}_bar`, `${base}_text`, `${base}_range`);
  });

  return uids;
}

// Codice eseguito nel frontend (item 'code'): applica all'entity di partenza la
// ricompensa dell'elemento bersaglio e POI elimina l'element_has_position dal DB.
//
// apply_consume_effects fa due cose: applica i rewards del bersaglio ai geni
// dell'entity E assegna al player proprietario dell'entity i scores del bersaglio
// (GameController::applyConsumeEffects legge rewards e scores dall'elemento).
//
// Ordine importante: l'elemento deve ancora esistere quando viene applicata la
// ricompensa, quindi la delete parte solo nella callback di successo.
function buildApplyGeneEffectsCode(targetEntityUid, elementUid) {
  return [
    '(function () {',
    "  var backUrl = (typeof window.BACK_URL !== 'undefined') ? window.BACK_URL : '';",
    "  if (typeof $ === 'undefined') { console.warn('[Consume] jQuery non disponibile, ricompensa non applicata'); return; }",
    '  $.ajax({',
    "    url: backUrl + '/api/auth/game/entity/apply_consume_effects',",
    "    type: 'POST',",
    '    data: {',
    `      entity_uid: ${JSON.stringify(targetEntityUid)},`,
    `      element_has_position_uid: ${JSON.stringify(elementUid)}`,
    '    }',
    '  }).done(function () {',
    '    // Ricompensa applicata: ora l elemento puo\' essere rimosso dal DB.',
    '    $.ajax({',
    "      url: backUrl + '/api/auth/game/element/delete_element_has_position',",
    "      type: 'POST',",
    '      data: {',
    `        element_has_position_uid: ${JSON.stringify(elementUid)}`,
    '      }',
    '    }).fail(function (error) {',
    "      console.error('[Consume] delete_element_has_position fallito:', error);",
    '    });',
    '  }).fail(function (error) {',
    "    console.error('[Consume] apply_gene_effects fallito:', error);",
    '  });',
    '})();',
  ].join('\n');
}

// Cancella il path del consume (linea + punti) disegnato con lo stesso requestId.
function clearConsumePathViaPusher(channelName, requestId, pathLength) {
  const clearItems = [];

  clearItems.push({
    type: 'update',
    uid: `${requestId}_line`,
    attributes: { renderable: false },
  });

  const totalDots = pathLength + 1;
  for (let i = 0; i < totalDots; i++) {
    clearItems.push({
      type: 'update',
      uid: `${requestId}_dot_${i}`,
      attributes: { renderable: false },
    });
  }

  pusher.trigger(channelName, 'draw_interface', {
    type: 'draw_interface',
    request_id: requestId + '_clear',
    player_id: playerId,
    items: clearItems,
  })
    .then(() => {
      console.log(`[Entity ${entityUid}] Consume path cleared successfully via Pusher`);
    })
    .catch((err) => {
      console.error(`[Entity ${entityUid}] Consume path clear FAILED: ${err.message}`);
    });
}

// Funzione per eseguire il consumo di un elemento.
// Costruisce l'array items e lo invia tramite pusher (come performAttack).
// Flusso: 1) path verso l'elemento, 2) cancellazione dell'elemento dall'interfaccia,
//         3) objectcode che applica la ricompensa dell'elemento all'entity.
function performConsume(targetEntityUid, elementUid, callback) {
  console.log(`[Entity ${entityUid}] performConsume called with entityUid: ${targetEntityUid}, elementUid: ${elementUid}, sessionCookie: ${!!sessionCookie}`);

  if (!sessionCookie) {
    console.log(`[Entity ${entityUid}] No session cookie, ensuring session...`);
    ensureSession((ok) => {
      if (!ok || !sessionCookie) {
        console.error(`[Entity ${entityUid}] Session ensure failed`);
        if (callback) callback({ success: false, error: 'No session cookie' });
        return;
      }
      console.log(`[Entity ${entityUid}] Session ensured, retrying performConsume`);
      performConsume(targetEntityUid, elementUid, callback);
    }, 10000);
    return;
  }

  // Prima ottieni la posizione corrente dell'entity
  let startPos = null;
  if (isPositionInitialized && localCurrentTileI !== null && localCurrentTileJ !== null) {
    startPos = { i: localCurrentTileI, j: localCurrentTileJ };
  }

  if (!startPos) {
    console.log(`[Entity ${entityUid}] Fetching current position from API...`);
    fetchCurrentPositionFromApi((result) => {
      if (result.success) {
        localCurrentTileI = result.tile_i;
        localCurrentTileJ = result.tile_j;
        isPositionInitialized = true;
        console.log(`[Entity ${entityUid}] Position fetched: (${result.tile_i}, ${result.tile_j})`);
        buildConsumeItems(result.tile_i, result.tile_j, targetEntityUid, elementUid, callback);
      } else {
        console.error(`[Entity ${entityUid}] Failed to get current position: ${result.error}`);
        if (callback) callback({ success: false, error: 'Failed to get current position' });
      }
    });
    return;
  }

  console.log(`[Entity ${entityUid}] Current position: (${startPos.i}, ${startPos.j})`);
  buildConsumeItems(startPos.i, startPos.j, targetEntityUid, elementUid, callback);
}

function buildConsumeItems(startI, startJ, targetEntityUid, elementUid, callback) {
  console.log(`[Entity ${entityUid}] buildConsumeItems called from (${startI}, ${startJ}) to element ${elementUid}`);

  try {
    // API getPosition per ottenere il tile su cui si trova l'elemento bersaglio
    fetchElementPositionFromApi(elementUid, (positionResult) => {
      if (!positionResult.success) {
        console.error(`[Entity ${entityUid}] fetchElementPositionFromApi failed: ${positionResult.error}`);
        callback({ success: false, error: 'Failed to get element position' });
        return;
      }

      const elementTileI = positionResult.tile_i;
      const elementTileJ = positionResult.tile_j;

      console.log(`[Entity ${entityUid}] Consume target element position: (${elementTileI}, ${elementTileJ})`);

      getWalkableFromMap((walkableResult) => {
        if (!walkableResult.success) {
          console.error(`[Entity ${entityUid}] getWalkableFromMap failed: ${walkableResult.error}`);
          callback({ success: false, error: 'Failed to get walkable array' });
          return;
        }

        getTileCoordinatesFromMap((coordinatesResult) => {
          let tileCoordinates = null;
          if (coordinatesResult.success) {
            tileCoordinates = coordinatesResult.tile_coordinates;
          }

          // Nel consume l'entity sale SOPRA l'elemento (a differenza dell'attack,
          // che si ferma sul tile adiacente): il path termina sul tile dell'elemento.
          const targetI = elementTileI;
          const targetJ = elementTileJ;

          const pathResult = findPathBFS(walkableResult.tile_walkable, startI, startJ, targetI, targetJ);

          if (!pathResult.success) {
            console.error(`[Entity ${entityUid}] No path to target element: ${pathResult.error}`);
            callback({ success: false, error: 'No path to target element' });
            return;
          }

          const requestId = 'consume_' + Date.now() + '_' + Math.floor(Math.random() * 100000);
          const channelName = 'player_' + playerId + '_channel';
          const pathAttributes = { scroll_group: MAP_SCROLL_GROUP, z_index: PATH_Z_INDEX };

          // ---- 1) Path verso l'elemento bersaglio ----
          const centers = [getTileCenter(startI, startJ, tileCoordinates)];
          pathResult.path.forEach((step) => {
            centers.push(getTileCenter(step.i, step.j, tileCoordinates));
          });

          const pathItems = [];

          pathItems.push({
            type: 'draw',
            object: {
              uid: `${requestId}_line`,
              type: 'multi_line',
              points: centers.map((center) => ({ x: center.x, y: center.y })),
              color: CONSUME_PATH_COLOR,
              thickness: 3,
              attributes: pathAttributes,
            },
          });

          centers.forEach((center, index) => {
            pathItems.push({
              type: 'draw',
              object: {
                uid: `${requestId}_dot_${index}`,
                type: 'circle',
                x: center.x,
                y: center.y,
                radius: index === 0 ? 8 : 6,
                color: CONSUME_PATH_COLOR,
                attributes: pathAttributes,
              },
            });
          });

          // ---- 2) + 3) Cancellazione dell'elemento e objectcode con la ricompensa ----
          // Rimuove dall'interfaccia tutto il disegno dell'elemento, poi esegue
          // l'objectcode che applica all'entity di partenza la ricompensa
          // indicata sull'elemento bersaglio.
          const uidsToClear = buildElementInterfaceUids(elementUid)
            .concat(buildElementGeneProgressUids(elementUid));

          const consumeItems = uidsToClear.map((uid) => ({ type: 'clear', uid: uid }));

          consumeItems.push({
            type: 'code',
            code: buildApplyGeneEffectsCode(targetEntityUid, elementUid),
            sleep: CONSUME_REWARD_CODE_SLEEP_MS,
          });

          console.log(`[Entity ${entityUid}] Sending consume path via Pusher on channel: ${channelName} (${pathItems.length} path items, ${consumeItems.length} consume items)`);

          pusher.trigger(channelName, 'draw_interface', {
            type: 'draw_interface',
            request_id: requestId,
            player_id: playerId,
            items: pathItems,
          })
            .then(() => {
              console.log(`[Entity ${entityUid}] Consume path sent successfully via Pusher`);
            })
            .catch((err) => {
              console.error(`[Entity ${entityUid}] Consume path FAILED: ${err.message}`);
            });

          // Movimento dell'entity verso l'elemento (stessa logica del movimento normale)
          moveEntityAlongPath(pathResult.path, startI, startJ, tileCoordinates, () => {
            console.log(`[Entity ${entityUid}] Consume movement onto the element completed`);

            // Arrivata sull'elemento: invia cancellazione + objectcode ricompensa
            pusher.trigger(channelName, 'draw_interface', {
              type: 'draw_interface',
              request_id: requestId + '_consume',
              player_id: playerId,
              items: consumeItems,
            })
              .then(() => {
                console.log(`[Entity ${entityUid}] Consume delete/reward items sent successfully via Pusher`);
                clearConsumePathViaPusher(channelName, requestId, pathResult.path.length);
                callback({
                  success: true,
                  entity_uid: targetEntityUid,
                  element_uid: elementUid,
                  target_tile: { i: targetI, j: targetJ },
                  path_length: pathResult.path.length,
                  cleared_uids: uidsToClear,
                });
              })
              .catch((err) => {
                console.error(`[Entity ${entityUid}] Consume delete/reward FAILED: ${err.message}`);
                clearConsumePathViaPusher(channelName, requestId, pathResult.path.length);
                callback({ success: false, error: 'Pusher failed: ' + err.message });
              });
          });
        });
      });
    });
  } catch (error) {
    console.error(`[Entity ${entityUid}] buildConsumeItems error: ${error.message}`);
    callback({ success: false, error: error.message });
  }
}

// ========== WebSocket Server ==========
const wss = new WebSocket.Server({ port: wsPort, host: '0.0.0.0' });

wss.on('listening', () => {
  console.log(`[Entity ${entityUid}] WebSocket server listening on 0.0.0.0:${wsPort}`);
});

wss.on('connection', (ws) => {
  ws.on('message', (message) => {
    try {
      const data = JSON.parse(message);

      // Gestisci i comandi ricevuti
      handleWebSocketCommand(data, ws);
    } catch (error) {
      console.error(`[WebSocket] Error parsing message:`, error.message);
      ws.send(JSON.stringify({ success: false, error: 'Invalid JSON' }));
    }
  });

  ws.on('close', () => {
    // Client disconnected
  });

  ws.on('error', (error) => {
    console.error(`[WebSocket] Error:`, error.message);
  });

  // Invia messaggio di benvenuto
  ws.send(JSON.stringify({
    success: true,
    message: 'Connected to entity',
    entity_uid: entityUid,
    position: { i: currentTileI, j: currentTileJ }
  }));
});

// Funzione per gestire i comandi WebSocket
function handleWebSocketCommand(data, ws) {
  const { command, params } = data;

  // Supporta sia params.target_i che data.target_i direttamente
  const moveParams = params || data;

  switch (command) {
    case 'move':
      // Esegui un movimento con azione specifica (up, down, left, right) o coordinate target
      if (moveParams && (moveParams.action || (moveParams.target_i !== undefined && moveParams.target_j !== undefined))) {
        performMovement(moveParams, (result) => {
          if (!result || !result.success) {
            console.error(`[Entity ${entityUid}] ⛔ Move failed: ${JSON.stringify(result)}`);
          }
          ws.send(JSON.stringify(result));
        });
      } else {
        ws.send(JSON.stringify({ success: false, error: 'Missing action or target coordinates' }));
      }
      break;

    case 'get_position':
      // Ritorna la posizione corrente (usa la posizione locale se disponibile, altrimenti quella dal env)
      const posI = localCurrentTileI !== null ? localCurrentTileI : currentTileI;
      const posJ = localCurrentTileJ !== null ? localCurrentTileJ : currentTileJ;
      ws.send(JSON.stringify({
        success: true,
        entity_uid: entityUid,
        position: { i: posI, j: posJ },
        source: isPositionInitialized ? 'local_cache' : 'environment'
      }));
      break;

    case 'get_position_api':
      // Ottiene la posizione attuale tramite API (endpoint dedicato)
      fetchCurrentPositionFromApi((result) => {
        if (result.success) {
          ws.send(JSON.stringify({
            success: true,
            entity_uid: entityUid,
            position: { i: result.tile_i, j: result.tile_j },
            source: 'api'
          }));
        } else {
          ws.send(JSON.stringify({
            success: false,
            error: 'Failed to fetch position from API'
          }));
        }
      });
      break;

    case 'division':
      // Avvia la divisione dell'entity tramite l'API dedicata del backend.
      // L'entity_uid può essere passato nei params; di default viene usata
      // l'entity gestita da questo container.
      const divisionTargetUid = (moveParams && moveParams.entity_uid) ? String(moveParams.entity_uid) : entityUid;
      if (!divisionTargetUid) {
        ws.send(JSON.stringify({ success: false, command: 'division', error: 'entity_uid mancante' }));
        break;
      }
      console.log(`[Entity ${entityUid}] Division requested (target: ${divisionTargetUid})`);
      triggerDivision(divisionTargetUid, (result) => {
        ws.send(JSON.stringify(Object.assign({ command: 'division' }, result)));
      });
      break;

    case 'attack': {
      const attackEntityUid = (moveParams && moveParams.entity_uid) ? String(moveParams.entity_uid) : entityUid;
      const attackElementUid = (moveParams && moveParams.element_uid) ? String(moveParams.element_uid) : null;
      console.log(`[Entity ${entityUid}] Attack requested (entity_uid: ${attackEntityUid}, element_uid: ${attackElementUid})`);
      performAttack(attackEntityUid, attackElementUid, (result) => {
        ws.send(JSON.stringify({
          success: result.success,
          command: 'attack',
          entity_uid: attackEntityUid,
          element_uid: attackElementUid,
          message: result.message || result.error || '',
        }));
      });
      break;
    }

    case 'consume': {
      // Consumo di un elemento: costruisce l'array items (path verso l'elemento,
      // cancellazione dell'elemento dall'interfaccia, objectcode con la
      // ricompensa per l'entity di partenza) e lo invia tramite Pusher.
      const consumeEntityUid = (moveParams && moveParams.entity_uid) ? String(moveParams.entity_uid) : entityUid;
      const consumeElementUid = (moveParams && moveParams.element_uid) ? String(moveParams.element_uid) : null;
      if (!consumeElementUid) {
        ws.send(JSON.stringify({ success: false, command: 'consume', error: 'element_uid mancante' }));
        break;
      }
      console.log(`[Entity ${entityUid}] Consume requested (entity_uid: ${consumeEntityUid}, element_uid: ${consumeElementUid})`);
      performConsume(consumeEntityUid, consumeElementUid, (result) => {
        ws.send(JSON.stringify({
          success: result.success,
          command: 'consume',
          entity_uid: consumeEntityUid,
          element_uid: consumeElementUid,
          message: result.message || result.error || '',
        }));
      });
      break;
    }

    case 'get_genes':
      // Ritorna i geni correnti
      ws.send(JSON.stringify({
        success: true,
        command: 'get_genes',
        genes: currentGenes
      }));
      break;

    case 'get_chimical_elements':
      // Ritorna gli elementi chimici del tile specificato o della posizione corrente
      const tileI = data.params?.tile_i ?? currentTileI;
      const tileJ = data.params?.tile_j ?? currentTileJ;

      const pathChimical = `/entities/chimical-elements?uid=${entityUid}`;
      const optionsChimical = {
        hostname: new URL(backendUrl).hostname,
        port: new URL(backendUrl).port || 80,
        path: pathChimical,
        method: 'GET',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'Cookie': sessionCookie
        },
      };

      const reqChimical = http.request(optionsChimical, (resChimical) => {
        let dataChimical = '';
        resChimical.on('data', (chunk) => { dataChimical += chunk; });
        resChimical.on('end', () => {
          try {
            const responseChimical = JSON.parse(dataChimical);
            ws.send(JSON.stringify({
              success: true,
              command: 'get_chimical_elements',
              chimical_elements: responseChimical.chimical_elements || [],
              tile_i: tileI,
              tile_j: tileJ
            }));
          } catch (error) {
            ws.send(JSON.stringify({
              success: false,
              command: 'get_chimical_elements',
              error: error.message
            }));
          }
        });
      });

      reqChimical.on('error', (error) => {
        ws.send(JSON.stringify({
          success: false,
          command: 'get_chimical_elements',
          error: error.message
        }));
      });

      reqChimical.end();
      break;

    default:
      ws.send(JSON.stringify({
        success: false,
        error: `Unknown command: ${command}`
      }));
  }
}

// Configurazione delle richieste di dati al map container: ogni dato è
// identificato dal comando WebSocket e dalla chiave della risposta che lo contiene.
const MAP_DATA_REQUESTS = {
  walkable: {
    requestIdPrefix: 'walkable',
    command: 'get_tile_walkable',
    responseKey: 'tile_walkable',
  },
  coordinates: {
    requestIdPrefix: 'coordinates',
    command: 'get_tile_coordinates',
    responseKey: 'tile_coordinates',
  },
};

// Richiede un dato al map container via WebSocket.
// Prova automaticamente: 1) via ws-gateway, 2) connessione diretta al map.
// Ogni richiesta usa un request_id univoco: vengono accettate SOLO le risposte
// con lo stesso request_id (il messaggio di benvenuto del map viene ignorato).
function requestMapData(config, callback) {
  const { requestIdPrefix, command, responseKey } = config;
  const requestId = requestIdPrefix + '_' + Date.now() + '_' + Math.floor(Math.random() * 100000);
  const maxAttempts = 3;

  // Trasporti provati in ordine: prima il ws-gateway, poi la connessione diretta
  const transports = [
    {
      label: 'ws-gateway',
      buildUrl: () => `ws://${wsGatewayHost}:${wsGatewayPort}?port=${mapWsPort}`,
    },
    {
      label: 'direct',
      buildUrl: () => `ws://${mapDirectHost}:${mapDirectPort}`,
    },
  ];

  let isSettled = false;

  const finish = (payload) => {
    if (isSettled) {
      return;
    }
    isSettled = true;
    callback(payload);
  };

  // Nessun trasporto ha fornito i dati: il movimento non può proseguire
  const failAll = () => {
    console.error(`[Entity ${entityUid}] ⛔ Map never provided ${responseKey} (requestId ${requestId})`);
    finish({ success: false, error: `${responseKey} not available from map`, request_id: requestId });
  };

  // Passa al tentativo successivo (stesso trasporto, poi il trasporto successivo)
  const nextAttempt = (transportIndex, attemptIndex) => {
    if (isSettled) {
      return;
    }
    if (attemptIndex + 1 < maxAttempts) {
      setTimeout(() => attemptTransport(transportIndex, attemptIndex + 1), WALKABLE_RETRY_DELAY_MS);
      return;
    }
    if (transportIndex + 1 < transports.length) {
      attemptTransport(transportIndex + 1, 0);
      return;
    }
    failAll();
  };

  const attemptTransport = (transportIndex, attemptIndex) => {
    if (isSettled) {
      return;
    }

    const transport = transports[transportIndex];
    const mapWsUrl = transport.buildUrl();
    console.log(`[Entity ${entityUid}] Requesting ${responseKey} via ${transport.label}: ${mapWsUrl} (attempt ${attemptIndex + 1}/${maxAttempts})`);

    const ws = new WebSocket(mapWsUrl);
    let isAttemptSettled = false;

    // Risolve il tentativo una sola volta (timeout, risposta, errore o chiusura)
    const settleAttempt = (handler) => {
      if (isAttemptSettled) {
        return false;
      }
      isAttemptSettled = true;
      clearTimeout(timeout);
      try {
        ws.close();
      } catch (error) {
        // Socket già chiuso: nessuna azione necessaria
      }
      handler();
      return true;
    };

    const timeout = setTimeout(() => {
      settleAttempt(() => {
        console.log(`[Entity ${entityUid}] Timeout (${WALKABLE_RESPONSE_TIMEOUT_MS}ms) for ${responseKey} via ${transport.label}`);
        nextAttempt(transportIndex, attemptIndex);
      });
    }, WALKABLE_RESPONSE_TIMEOUT_MS);

    ws.on('open', () => {
      ws.send(JSON.stringify({ request_id: requestId, command: command }));
    });

    ws.on('message', (data) => {
      let response;
      try {
        response = JSON.parse(data.toString());
      } catch (error) {
        // Frame non JSON: non è la risposta che cerchiamo
        return;
      }

      // Ignora i messaggi che non sono la risposta alla nostra richiesta
      // (es. il messaggio di benvenuto del map) → non risolviamo più il
      // movimento con un falso errore.
      if (String(response.request_id || '') !== String(requestId)) {
        return;
      }

      settleAttempt(() => {
        if (response.success && Array.isArray(response[responseKey])) {
          const data = response[responseKey];
          const dimensions = response.dimensions || { rows: data.length, cols: data[0]?.length || 0 };
          const offset = response.offset || { i: 0, j: 0 };
          // L'offset viaggia anche come proprieta' dell'array: findPathBFS e
          // getTileCenter lo usano per convertire le coordinate grezze (i,j)
          // negli indici della matrice (che include le celle extended).
          data.offset = offset;
          console.log(`[Entity ${entityUid}] Received ${responseKey}: ${dimensions.rows}x${dimensions.cols} offset=${offset.i},${offset.j}`);
          finish({ success: true, [responseKey]: data, dimensions, offset });
          return;
        }

        if (response.success && response[responseKey] === null) {
          // Il map non ha ancora caricato i dati: riprova
          console.error(`[Entity ${entityUid}] Map ${responseKey} not ready yet (attempt ${attemptIndex + 1}/${maxAttempts})`);
        } else {
          console.error(`[Entity ${entityUid}] Invalid response from map for ${command}: ${JSON.stringify(response)}`);
        }

        nextAttempt(transportIndex, attemptIndex);
      });
    });

    ws.on('error', (error) => {
      settleAttempt(() => {
        console.log(`[Entity ${entityUid}] ${transport.label} error: ${error.message}`);
        nextAttempt(transportIndex, attemptIndex);
      });
    });

    ws.on('close', () => {
      // Connessione chiusa senza una risposta valida: riprova
      settleAttempt(() => nextAttempt(transportIndex, attemptIndex));
    });
  };

  // Inizia con il primo trasporto (ws-gateway)
  attemptTransport(0, 0);
}

// Ottiene l'array walkable (flag 0/1 per tile) dal map container via WebSocket
function getWalkableFromMap(callback) {
  return requestMapData(MAP_DATA_REQUESTS.walkable, callback);
}

// Ottiene la matrice delle coordinate (pixel) dei tile dal map container:
// ha la STESSA forma dell'array walkable ([i][j]) e ogni cella contiene
// { center, top_left, top_right, bottom_left, bottom_right } oppure null.
function getTileCoordinatesFromMap(callback) {
  return requestMapData(MAP_DATA_REQUESTS.coordinates, callback);
}

// Algoritmo BFS per trovare il percorso più breve tra due punti su una griglia walkable.
// Le coordinate (i,j) sono quelle grezze del tile; la matrice include le celle
// extended ed e' indicizzata con un offset (tileWalkable.offset).
function findPathBFS(tileWalkable, startI, startJ, targetI, targetJ) {
  const rows = tileWalkable.length;
  const cols = tileWalkable[0]?.length || 0;
  const off = tileWalkable.offset || { i: 0, j: 0 };

  // Conversione coordinate grezze -> indici di matrice
  const toIdx = (i, j) => ({ i: i - off.i, j: j - off.j });
  const inBounds = (mi, mj) => mi >= 0 && mi < rows && mj >= 0 && mj < cols;

  const s = toIdx(startI, startJ);
  const t = toIdx(targetI, targetJ);

  // Verifica che le coordinate siano valide
  if (!inBounds(s.i, s.j) || !inBounds(t.i, t.j)) {
    return { success: false, error: 'Coordinates out of bounds' };
  }

  // Verifica che start e target siano walkable
  if (!tileWalkable[s.i][s.j] || !tileWalkable[t.i][t.j]) {
    return { success: false, error: 'Start or target position is not walkable' };
  }

  // Se start === target, ritorna un percorso vuoto
  if (startI === targetI && startJ === targetJ) {
    return { success: true, path: [], distance: 0 };
  }

  // Direzioni: su, giù, destra, sinistra
  const directions = [
    { di: -1, dj: 0, name: 'up' },
    { di: 1, dj: 0, name: 'down' },
    { di: 0, dj: 1, name: 'right' },
    { di: 0, dj: -1, name: 'left' }
  ];

  // BFS
  const visited = Array.from({ length: rows }, () => Array(cols).fill(false));
  const queue = [{ i: startI, j: startJ, path: [] }];
  visited[s.i][s.j] = true;

  while (queue.length > 0) {
    const current = queue.shift();

    for (const dir of directions) {
      const newI = current.i + dir.di;
      const newJ = current.j + dir.dj;
      const n = toIdx(newI, newJ);

      // Verifica bounds e se è walkable e non visitato
      if (inBounds(n.i, n.j) &&
          tileWalkable[n.i][n.j] && !visited[n.i][n.j]) {

        const newPath = [...current.path, { action: dir.name, i: newI, j: newJ }];

        // Se abbiamo raggiunto il target
        if (newI === targetI && newJ === targetJ) {
          return {
            success: true,
            path: newPath,
            distance: newPath.length
          };
        }

        visited[n.i][n.j] = true;
        queue.push({ i: newI, j: newJ, path: newPath });
      }
    }
  }

  return { success: false, error: 'No path found to target' };
}

// Funzione per disegnare il path come linea rossa con punti al centro dei tile.
// I centri dei tile arrivano dalla matrice tile_coordinates del map container
// (coordinate pixel reali); se non disponibili si usa la griglia teorica.
function drawPathViaPusher(path, currentI, currentJ, targetI, targetJ, tileCoordinates) {
  if (!path || path.length === 0) {
    console.log(`[Entity ${entityUid}] No path to draw`);
    return;
  }

  const requestId = 'path_' + Date.now();
  lastPathRequestId = requestId; // Salva il requestId per poterlo cancellare dopo
  const pathColor = '0xEF4444'; // Rosso per il path

  // Costruisci gli elementi del path da disegnare
  const pathItems = [];
  // Il path fa parte dello scroll group della mappa: così resta allineato ai tile
  const pathAttributes = { scroll_group: MAP_SCROLL_GROUP, z_index: PATH_Z_INDEX };

  // Centri (pixel) di tutti i tile del path, incluso quello di partenza:
  // le coordinate arrivano dalla matrice tile_coordinates del map container
  const centers = [getTileCenter(currentI, currentJ, tileCoordinates)];

  path.forEach((step) => {
    centers.push(getTileCenter(step.i, step.j, tileCoordinates));
  });

  const withoutCoordinates = centers.filter((center) => !center.fromCoordinates).length;
  const coordinatesSource = tileCoordinates ? 'tile coordinates' : 'fallback grid';
  console.log(`[Entity ${entityUid}] Drawing path with ${centers.length} points (${coordinatesSource}, ${withoutCoordinates} without coordinates)`);

  // Disegna le linee che collegano i punti: il frontend legge object.points,
  // quindi si invia un unico multi_line con tutti i centri dei tile
  pathItems.push({
    type: 'draw',
    object: {
      uid: `${requestId}_line`,
      type: 'multi_line',
      points: centers.map((center) => ({ x: center.x, y: center.y })),
      color: pathColor,
      thickness: 3,
      attributes: pathAttributes,
    },
  });

  // Disegna i punti (cerchi) al centro di ogni tile, con le coordinate pixel
  // reali dei tile (center di json_coordinates)
  centers.forEach((center, index) => {
    const isStart = index === 0;
    pathItems.push({
      type: 'draw',
      object: {
        uid: `${requestId}_dot_${index}`,
        type: 'circle',
        x: center.x,
        y: center.y,
        radius: isStart ? 8 : 6,
        color: pathColor,
        attributes: pathAttributes,
      },
    });
  });

  const drawPayload = {
    type: 'draw_interface',
    request_id: requestId,
    player_id: playerId,
    items: pathItems,
  };

  // Invia tramite Pusher (stesso pattern del container alert)
  const channelName = 'player_' + playerId + '_channel';
  console.log(`[Entity ${entityUid}] Drawing path via Pusher on channel: ${channelName}`);

  pusher.trigger(channelName, 'draw_interface', drawPayload)
    .then(() => {
      console.log(`[Entity ${entityUid}] Path drawn successfully via Pusher`);
    })
    .catch((err) => {
      console.error(`[Entity ${entityUid}] ⛔ Pusher draw FAILED`);
      console.error(`[Entity ${entityUid}]   Channel : ${channelName}`);
      console.error(`[Entity ${entityUid}]   Target  : ${reverbScheme}://${reverbHost}:${reverbPort}`);
      console.error(`[Entity ${entityUid}]   Message : ${err.message || '(no message)'}`);
    });
}

// Funzione per cancellare il path disegnato (linee e punti)
function clearPathViaPusher(pathLength) {
  if (!lastPathRequestId) {
    console.log(`[Entity ${entityUid}] No path to clear`);
    return;
  }

  // Usa lo stesso requestId usato per disegnare il path
  const requestId = lastPathRequestId;

  // Costruisci gli elementi da rimuovere (linee e punti)
  const clearItems = [];

  // Cancella la linea del path (un unico multi_line con i centri dei tile)
  clearItems.push({
    type: 'update',
    uid: `${requestId}_line`,
    attributes: { renderable: false },
  });

  // Cancella i punti (pathLength + 1 punti, incluso start)
  const totalDots = pathLength + 1;
  for (let i = 0; i < totalDots; i++) {
    clearItems.push({
      type: 'update',
      uid: `${requestId}_dot_${i}`,
      attributes: { renderable: false },
    });
  }

  const clearPayload = {
    type: 'draw_interface',
    request_id: requestId,
    player_id: playerId,
    items: clearItems,
  };

  const channelName = 'player_' + playerId + '_channel';
  console.log(`[Entity ${entityUid}] Clearing path via Pusher on channel: ${channelName}`);

  pusher.trigger(channelName, 'draw_interface', clearPayload)
    .then(() => {
      console.log(`[Entity ${entityUid}] Path cleared successfully via Pusher`);
    })
    .catch((err) => {
      console.error(`[Entity ${entityUid}] ⛔ Pusher clear FAILED: ${err.message}`);
    });
}

// Centro (pixel) del tile (i, j) letto dalla matrice tile_coordinates del map
// container (json_coordinates.center di BirthRegionDetail).
// Fallback: griglia teorica (TILE_SIZE / MAP_START_X/Y) quando il tile non ha
// coordinate salvate, così il movimento dell'entity non si blocca mai.
function getTileCenter(i, j, tileCoordinates) {
  // La matrice include le celle extended ed e' indicizzata con un offset
  const off = (tileCoordinates && tileCoordinates.offset) ? tileCoordinates.offset : { i: 0, j: 0 };
  const mi = i - off.i;
  const mj = j - off.j;
  const coordinates = (tileCoordinates && tileCoordinates[mi]) ? tileCoordinates[mi][mj] : null;
  const center = coordinates ? coordinates.center : null;

  if (center && typeof center.x === 'number' && typeof center.y === 'number') {
    return { x: center.x, y: center.y, fromCoordinates: true };
  }

  // Fallback: griglia assoluta (le coordinate salvate includono gia'
  // l'offset extended, quindi la griglia teorica lo applica allo stesso modo)
  return {
    x: MAP_START_X + ((j - off.j) * TILE_SIZE) + (TILE_SIZE / 2),
    y: MAP_START_Y + ((i - off.i) * TILE_SIZE) + (TILE_SIZE / 2),
    fromCoordinates: false,
  };
}

// Codice eseguito nel frontend (item 'code') per spostare l'entityDraw:
// l'immagine dell'entity ha come uid lo uid dell'entity, mentre tutti gli altri
// oggetti del disegno (pannello, testi, bottoni, barre) sono elencati in
// attributes.uids dal backend (EntityDraw::attachUidCollectionAttribute).
// Il testo "I: x - J: y" viene aggiornato con la posizione del tile raggiunto.
function buildMoveEntityDrawCode(fromI, fromJ, toI, toJ, tileCoordinates) {
  const fromCenter = getTileCenter(fromI, fromJ, tileCoordinates);
  const toCenter = getTileCenter(toI, toJ, tileCoordinates);
  const deltaX = toCenter.x - fromCenter.x;
  const deltaY = toCenter.y - fromCenter.y;
  const positionText = `I: ${toI} - J: ${toJ}`;

  return [
    '(function () {',
    `  var rootUid = ${JSON.stringify(entityUid)};`,
    `  var textUid = ${JSON.stringify(entityUid + '_text_row_2')};`,
    `  var positionText = ${JSON.stringify(positionText)};`,
    `  var deltaX = ${deltaX};`,
    `  var deltaY = ${deltaY};`,
    '  var rootObject = (typeof objects !== "undefined") ? objects[rootUid] : null;',
    '  if (!rootObject) { console.warn("[EntityDraw] immagine entity non trovata:", rootUid); return; }',
    '  var uids = (rootObject.attributes && Array.isArray(rootObject.attributes.uids)) ? rootObject.attributes.uids : [rootUid];',
    '  var positionTileUid = rootUid + "_position_tile";',
    '  uids.forEach(function (uid) {',
    '    if (uid === rootUid || uid === positionTileUid) return; // immagine e position_tile aggiornati dagli item update',
    '    var entityObject = objects[uid];',
    '    if (!entityObject) return;',
    '    if (typeof entityObject.x === "number") entityObject.x += deltaX;',
    '    if (typeof entityObject.y === "number") entityObject.y += deltaY;',
    '    if (Array.isArray(entityObject.points)) {',
    '      entityObject.points = entityObject.points.map(function (point) { return { x: point.x + deltaX, y: point.y + deltaY }; });',
    '    }',
    '    if (uid === textUid) entityObject.text = positionText;',
    '    if (typeof redrawShapeFromObject === "function") redrawShapeFromObject(uid);',
    '  });',
    '})();',
  ].join('\n');
}

// Costruisce gli item 'draw_interface' che, tra un movimento e l'altro, spostano
// l'entityDraw dal tile (fromI, fromJ) al tile (toI, toJ) e aggiornano il testo
// "I: x - J: y" con la nuova posizione.
// Tra gli items sono inclusi anche gli update dei tile: il tile di partenza
// (ora libero) riceve gli eventi over (hover), quello di arrivo — occupato
// dall'entity — li perde. Il frontend gestisce add/remove con l'attributo
// update 'interactive_events' (stash + rebind dei listener PIXI).
// Codice eseguito nel frontend (item 'code') per ripristinare il colore
// originale dei tile di origine e arrivo dopo un movimento: l'hover dei tile
// (script pointerover generato da GenerateMapJob) cambia solo shape.tint
// (overlay rosso), mentre objects[uid].color conserva SEMPRE il colore di
// origine → basta riapplicarlo per "togliere" il colore over rimasto appeso.
function buildResetTilesOverColorCode(fromTileUid, toTileUid) {
  return [
    '(function () {',
    `  var tileUids = ${JSON.stringify([fromTileUid, toTileUid])};`,
    '  tileUids.forEach(function (uid) {',
    '    var shape = (typeof shapes !== "undefined") ? shapes[uid] : null;',
    '    var object = (typeof objects !== "undefined") ? objects[uid] : null;',
    '    if (shape && object && object.color !== undefined && object.color !== null) {',
    '      shape.tint = object.color;',
    '    }',
    '  });',
    '})();',
  ].join('\n');
}

function buildEntityDrawMoveItems(fromI, fromJ, toI, toJ, tileCoordinates) {
  const toCenter = getTileCenter(toI, toJ, tileCoordinates);

  // Uid dei tile quadrati della mappa (vedi GenerateMapJob: 'square_<i>_<j>')
  const fromTileUid = 'square_' + fromI + '_' + fromJ;
  const toTileUid = 'square_' + toI + '_' + toJ;

  return [
    {
      // Immagine dell'entity: uid uguale allo uid dell'entity (vedi EntityDraw).
      // Lo z_index viene ribadito a ogni step per garantire che l'entity resti
      // sopra il path (PATH_Z_INDEX = 9000) durante il movimento.
      type: 'update',
      uid: entityUid,
      attributes: { x: toCenter.x, y: toCenter.y, z_index: ENTITY_Z_INDEX },
    },
    {
      // TileDraw posizione: memorizza tile_i/tile_j/map_detail_id correnti.
      // movement_ws legge da qui per calcolare il target del prossimo movimento.
      type: 'update',
      uid: entityUid + '_position_tile',
      attributes: {
        x: toCenter.x,
        y: toCenter.y,
        tile_i: toI,
        tile_j: toJ,
        map_detail_id: currentMovementMapDetailId || entityMapDetailId,
      },
    },
    {
      // Tile di partenza: l'entity lo ha lasciato → riaggancia gli eventi over
      type: 'update',
      uid: fromTileUid,
      attributes: {
        interactive_events: { add: ['pointerover', 'pointerout'] },
      },
    },
    {
      // Tile di arrivo: ora occupato dall'entity → rimuove gli eventi over
      type: 'update',
      uid: toTileUid,
      attributes: {
        interactive_events: { remove: ['pointerover', 'pointerout'] },
      },
    },
    {
      // Ripristina il colore originale dei tile di origine e arrivo (toglie
      // l'over-color rosso lasciato da un hover precedente)
      type: 'code',
      code: buildResetTilesOverColorCode(fromTileUid, toTileUid),
    },
    {
      // Tutti gli altri oggetti dell'entity (pannello, testi, bottoni, barre)
      type: 'code',
      code: buildMoveEntityDrawCode(fromI, fromJ, toI, toJ, tileCoordinates),
    },
  ];
}

// Invia al frontend lo spostamento dell'entityDraw e l'aggiornamento del testo
// con la posizione (I / J) del tile raggiunto.
function moveEntityDrawBetweenTiles(fromI, fromJ, toI, toJ, tileCoordinates) {
  const toCenter = getTileCenter(toI, toJ, tileCoordinates);

  const payload = {
    type: 'draw_interface',
    request_id: 'entity_move_' + Date.now() + '_' + Math.floor(Math.random() * 100000),
    player_id: playerId,
    items: buildEntityDrawMoveItems(fromI, fromJ, toI, toJ, tileCoordinates),
  };

  const channelName = 'player_' + playerId + '_channel';
  pusher.trigger(channelName, 'draw_interface', payload)
    .then(() => {
      console.log(`[Entity ${entityUid}] EntityDraw moved to tile (${toI}, ${toJ}) → pixel (${toCenter.x}, ${toCenter.y})`);
    })
    .catch((err) => {
      console.error(`[Entity ${entityUid}]  EntityDraw move FAILED: ${err.message}`);
    });
}

// Funzione per muovere l'entity tile per tile con animazione: sposta l'entityDraw
// (usando le coordinate pixel dei tile) e aggiorna il testo "I: x - J: y".
// Al termine del movimento (una sola volta) le variabili locali i/j, che
// contengono la posizione finale, vengono persistite sul DB tramite l'API
// update_position.
// Invia tutti i dati del movimento in un'unica chiamata Pusher
function moveEntityAlongPath(path, startI, startJ, tileCoordinates, callback) {
  if (!path || path.length === 0) {
    console.log(`[Entity ${entityUid}] No path to move along`);
    if (callback) callback();
    return;
  }

  // Tile di partenza: serve per spostare l'entityDraw e per aggiornare il testo
  // "I: x - J: y" tra un movimento e l'altro
  let previousTileI = startI;
  let previousTileJ = startJ;

  const totalSteps = path.length;
  const moveInterval = 400; // 400ms per tile

  console.log(`[Entity ${entityUid}] Starting movement along ${totalSteps} tiles`);

  // Prepara tutti i step del movimento
  const movementSteps = path.map((step, index) => ({
    tile_i: step.i,
    tile_j: step.j,
    step: index + 1,
    delay_ms: (index + 1) * moveInterval,
  }));

  // Invia tutti i dati del movimento in un'unica chiamata Pusher
  const movePayload = {
    type: 'entity_movement',
    entity_uid: entityUid,
    steps: movementSteps,
    total_steps: totalSteps,
    interval_ms: moveInterval,
    path_length: totalSteps,
  };

  const channelName = 'player_' + playerId + '_channel';
  console.log(`[Entity ${entityUid}] Sending movement data via Pusher on channel: ${channelName}`);

  pusher.trigger(channelName, 'entity_movement', movePayload)
    .then(() => {
      console.log(`[Entity ${entityUid}] Movement data sent successfully via Pusher`);
    })
    .catch((err) => {
      console.error(`[Entity ${entityUid}] ⛔ Movement data FAILED: ${err.message}`);
    });

  // Aggiorna la posizione locale dopo l'invio
  let currentStep = 0;
  const updatePosition = () => {
    if (currentStep >= totalSteps) {
      console.log(`[Entity ${entityUid}] Movement completed!`);
      // Movimento terminato: le variabili locali i/j contengono la posizione
      // finale, che viene persistita sul DB con UNA SOLA chiamata API
      updateEntityPositionOnApi(localCurrentTileI, localCurrentTileJ);
      // Cancella il path una volta arrivati alla fine
      clearPathViaPusher(totalSteps);
      if (callback) callback();
      return;
    }

    const step = path[currentStep];
    localCurrentTileI = step.i;
    localCurrentTileJ = step.j;

    // Sposta l'entityDraw dal tile precedente a quello appena raggiunto e
    // aggiorna il testo con la posizione (I: x - J: y)
    moveEntityDrawBetweenTiles(previousTileI, previousTileJ, step.i, step.j, tileCoordinates);
    previousTileI = step.i;
    previousTileJ = step.j;

    currentStep++;

    setTimeout(updatePosition, moveInterval);
  };

  // Inizia l'aggiornamento della posizione locale
  setTimeout(updatePosition, moveInterval);
}

// Ultima posizione (i, j) scritta con successo sul DB: evita di ripetere la
// chiamata API quando le variabili locali non sono cambiate
let lastPersistedTileI = null;
let lastPersistedTileJ = null;
// map_detail_id del tile cliccato che ha avviato il movimento corrente: viene
// usato nell'update della posizione finale (può differire dalla mappa
// dell'entity se il tile cliccato appartiene a un'altra mappa)
let currentMovementMapDetailId = null;

// Aggiorna sul DB la posizione dell'entity tramite l'API dedicata
// (POST /api/auth/game/entity/update_position).
// Viene chiamata una sola volta, al termine del movimento, con le variabili
// locali i/j aggiornate sull'ultimo tile raggiunto. Le chiamate sono
// instradate nella coda 'movement', indipendente dalle richieste di background.
function updateEntityPositionOnApi(tileI, tileJ, callback) {
  const finish = (result) => {
    if (callback) callback(result);
  };

  const numericI = Number(tileI);
  const numericJ = Number(tileJ);

  if (!Number.isFinite(numericI) || !Number.isFinite(numericJ)) {
    console.error(`[Entity ${entityUid}] ⛔ Position update skipped: invalid coordinates (${tileI}, ${tileJ})`);
    finish({ success: false, error: 'Invalid tile coordinates' });
    return;
  }

  if (!sessionCookie) {
    console.error(`[Entity ${entityUid}] ⛔ Position update skipped: no session cookie`);
    finish({ success: false, error: 'No session cookie' });
    return;
  }

  // Posizione già scritta sul DB: nessuna chiamata necessaria
  if (lastPersistedTileI === numericI && lastPersistedTileJ === numericJ) {
    finish({ success: true, tile_i: numericI, tile_j: numericJ, skipped: true });
    return;
  }

  // map_detail_id: usa quello del tile cliccato (currentMovementMapDetailId)
  // o quello dell'entity (env). Invia solo se è un numero valido > 0 per non
  // sovrascrivere il valore corretto con 0/null.
  const mapDetailIdToSend = currentMovementMapDetailId || entityMapDetailId;
  const payloadObj = {
    entity_uid: entityUid,
    tile_i: numericI,
    tile_j: numericJ,
  };
  if (mapDetailIdToSend !== null && mapDetailIdToSend !== undefined && Number(mapDetailIdToSend) > 0) {
    payloadObj.map_detail_id = Number(mapDetailIdToSend);
  }
  const payload = JSON.stringify(payloadObj);

  enqueueApiCallToQueue(MOVEMENT_QUEUE, (done) => {
    // Guardia contro doppie risoluzioni (es. timeout + errore): la coda viene
    // sbloccata e il callback chiamato una sola volta
    let settled = false;
    const settle = (result) => {
      if (settled) {
        return;
      }
      settled = true;
      done();
      finish(result);
    };

    const options = {
      hostname: new URL(backendUrl).hostname,
      port: new URL(backendUrl).port || 80,
      path: '/api/auth/game/entity/update_position',
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'Content-Length': Buffer.byteLength(payload),
        'Cookie': sessionCookie,
        'X-XSRF-TOKEN': xsrfToken
      },
    };

    const req = http.request(options, (res) => {
      let data = '';
      res.on('data', (chunk) => { data += chunk; });
      res.on('end', () => {
        try {
          const response = JSON.parse(data);
          if (response.success) {
            lastPersistedTileI = numericI;
            lastPersistedTileJ = numericJ;
            console.log(`[Entity ${entityUid}] Position updated on DB: I: ${numericI} - J: ${numericJ}`);
            if (response.is_extended) {
              // Tile extended (bordo della mappa): chiama changemap per
              // passare al MapDetail adiacente (se esiste)
              console.log(`[Entity ${entityUid}] ⚠️ Arrivato su tile EXTENDED (${numericI}, ${numericJ}) - changemap`);
              callChangeMapApi(numericI, numericJ, mapDetailIdToSend);
            }
            settle({ success: true, tile_i: numericI, tile_j: numericJ, is_extended: !!response.is_extended });
            return;
          }

          if (handleAuthFailure(res, 'updateEntityPosition')) {
            // Sessione scaduta → il re-login è stato avviato: la posizione
            // non è stata salvata, verrà ritentata al prossimo step
          } else {
            console.error(`[Entity ${entityUid}] ⛔ Position update failed (status ${res.statusCode}): ${response.message || 'Unknown error'}`);
          }
        } catch (error) {
          if (handleAuthFailure(res, 'updateEntityPosition')) {
            // re-login avviato
          } else {
            console.error(`[Entity ${entityUid}] Error parsing position update response: ${error.message}. Status: ${res.statusCode}`);
          }
          data = error.message;
        }

        settle({ success: false, error: data });
      });
    });

    req.on('error', (error) => {
      console.error(`[Entity ${entityUid}] Error updating position on DB: ${error.message}`);
      settle({ success: false, error: error.message });
    });

    // Se il backend non risponde, non bloccare la coda delle API
    req.setTimeout(API_REQUEST_TIMEOUT_MS, () => {
      req.destroy(new Error(`timeout after ${API_REQUEST_TIMEOUT_MS}ms`));
    });

    req.write(payload);
    req.end();
  });
}

// Chiama l'API changemap quando l'entity arriva su un tile extended:
// il backend sposta l'entity sul tile sorgente del MapDetail adiacente.
// Solo log dell'esito: il ridisegno della mappa non e' ancora gestito.
function callChangeMapApi(tileI, tileJ, mapDetailId) {
  if (!sessionCookie) {
    console.error(`[Entity ${entityUid}] ⛔ changemap skipped: no session cookie`);
    return;
  }
  if (mapDetailId === null || mapDetailId === undefined || Number(mapDetailId) <= 0) {
    console.error(`[Entity ${entityUid}] ⛔ changemap skipped: map_detail_id non valido (${mapDetailId})`);
    return;
  }

  const payload = JSON.stringify({
    entity_uid: entityUid,
    tile_i: Number(tileI),
    tile_j: Number(tileJ),
    map_detail_id: Number(mapDetailId),
  });

  enqueueApiCallToQueue(MOVEMENT_QUEUE, (done) => {
    const options = {
      hostname: new URL(backendUrl).hostname,
      port: new URL(backendUrl).port || 80,
      path: '/api/auth/game/entity/change_map',
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'Content-Length': Buffer.byteLength(payload),
        'Cookie': sessionCookie,
        'X-XSRF-TOKEN': xsrfToken
      },
    };

    const req = http.request(options, (res) => {
      let data = '';
      res.on('data', (chunk) => { data += chunk; });
      res.on('end', () => {
        try {
          const response = JSON.parse(data);
          if (response.success) {
            if (response.changed) {
              console.log(`[Entity ${entityUid}] 🗺️ changemap OK: ora in map_detail ${response.map_detail_id} tile (${response.tile_i}, ${response.tile_j})`);
            } else {
              console.log(`[Entity ${entityUid}] changemap: nessun cambio mappa (${response.message || 'n/a'})`);
            }
          } else if (handleAuthFailure(res, 'changeMap')) {
            // re-login avviato
          } else {
            console.error(`[Entity ${entityUid}] ⛔ changemap failed (status ${res.statusCode}): ${response.message || 'Unknown error'}`);
          }
        } catch (error) {
          if (!handleAuthFailure(res, 'changeMap')) {
            console.error(`[Entity ${entityUid}] Error parsing changemap response: ${error.message}. Status: ${res.statusCode}`);
          }
        }
        done();
      });
    });

    req.on('error', (error) => {
      console.error(`[Entity ${entityUid}] Error calling changemap: ${error.message}`);
      done();
    });

    req.setTimeout(API_REQUEST_TIMEOUT_MS, () => {
      req.destroy(new Error(`timeout after ${API_REQUEST_TIMEOUT_MS}ms`));
    });

    req.write(payload);
    req.end();
  });
}

// Funzione per eseguire un movimento specifico
// Utilizza WebSocket per ottenere l'array walkable dal map container
// e calcola il percorso con BFS dalla posizione attuale al target
// Supporta sia coordinate target (target_i, target_j) che azioni (up, down, left, right)
function performMovement(params, callback) {
  // map_detail_id del tile cliccato (opzionale): usato nell'update della
  // posizione finale; se assente si usa quello dell'entity (env)
  if (params && params.map_detail_id !== undefined && params.map_detail_id !== null) {
    currentMovementMapDetailId = Number(params.map_detail_id);
  } else {
    currentMovementMapDetailId = null;
  }

  if (!sessionCookie) {
    // Sessione non ancora pronta (login al boot in corso o riprovato):
    // aspetta (attivando il login) prima di rinunciare.
    ensureSession((ok) => {
      if (!ok || !sessionCookie) {
        callback({ success: false, error: 'No session cookie (login non riuscito)' });
        return;
      }
      performMovement(params, callback);
    }, 10000);
    return;
  }

  // Determina le coordinate target
  let targetI, targetJ;

  if (params.target_i !== undefined && params.target_j !== undefined) {
    // Modalità coordinate: clicco su un tile
    targetI = Number(params.target_i);
    targetJ = Number(params.target_j);
  } else if (params.action) {
    // Modalità azione: uso le freccette (up, down, left, right)
    const action = params.action.toLowerCase();
    const actionMap = {
      'up': { di: -1, dj: 0 },
      'down': { di: 1, dj: 0 },
      'left': { di: 0, dj: -1 },
      'right': { di: 0, dj: 1 },
    };

    if (!actionMap[action]) {
      callback({ success: false, error: `Invalid action: ${params.action}` });
      return;
    }

    // Per le azioni, abbiamo bisogno della posizione corrente prima di calcolare il target
    const getPositionForAction = () => {
      if (isPositionInitialized && localCurrentTileI !== null && localCurrentTileJ !== null) {
        return { i: localCurrentTileI, j: localCurrentTileJ };
      }
      return null;
    };

    const currentPos = getPositionForAction();
    if (!currentPos) {
      // Se non abbiamo la posizione, la otteniamo dall'API
      fetchCurrentPositionFromApi((result) => {
        if (result.success) {
          localCurrentTileI = result.tile_i;
          localCurrentTileJ = result.tile_j;
          isPositionInitialized = true;
          targetI = result.tile_i + actionMap[action].di;
          targetJ = result.tile_j + actionMap[action].dj;
          startMovement(targetI, targetJ, callback);
        } else {
          callback({ success: false, error: 'Failed to get current position for action' });
        }
      });
      return;
    }

    targetI = currentPos.i + actionMap[action].di;
    targetJ = currentPos.j + actionMap[action].dj;
  } else {
    callback({ success: false, error: 'Target coordinates (target_i, target_j) or action is required' });
    return;
  }

  // Avvia il movimento con le coordinate target calcolate
  startMovement(targetI, targetJ, callback);
}

// Funzione condivisa per avviare il movimento (usata sia da coordinate che da azioni)
function startMovement(targetI, targetJ, callback) {
  // Funzione per inizializzare la posizione (solo la prima volta tramite API)
  const initializePosition = (onInitialized) => {
    if (isPositionInitialized && localCurrentTileI !== null && localCurrentTileJ !== null) {
      console.log(`[Entity ${entityUid}] Using cached position: (${localCurrentTileI}, ${localCurrentTileJ})`);
      onInitialized({ success: true, tile_i: localCurrentTileI, tile_j: localCurrentTileJ });
    } else {
      console.log(`[Entity ${entityUid}] First time: fetching position from API...`);
      fetchCurrentPositionFromApi((result) => {
        if (result.success) {
          localCurrentTileI = result.tile_i;
          localCurrentTileJ = result.tile_j;
          isPositionInitialized = true;
          console.log(`[Entity ${entityUid}] Position initialized from API: (${localCurrentTileI}, ${localCurrentTileJ})`);
          onInitialized(result);
        } else {
          callback({ success: false, error: 'Failed to initialize position' });
        }
      });
    }
  };

  // Funzione per eseguire il movimento una volta ottenuti l'array walkable
  // e le coordinate (pixel) dei tile del birth region
  const executeMovementWithWalkable = (currentI, currentJ, tileWalkable, dimensions, tileCoordinates) => {
    // Calcola il percorso con BFS
    const pathResult = findPathBFS(tileWalkable, currentI, currentJ, targetI, targetJ);

    // Prepara il risultato JSON
    const movementResult = {
      entity_uid: entityUid,
      timestamp: new Date().toISOString(),
      current_position: {
        tile_i: currentI,
        tile_j: currentJ
      },
      target_position: {
        tile_i: targetI,
        tile_j: targetJ
      },
      path: pathResult.success ? pathResult.path : [],
      path_found: pathResult.success,
      distance: pathResult.success ? pathResult.distance : null,
      walkable_dimensions: dimensions,
      tile_coordinates_available: !!(tileCoordinates && tileCoordinates.length),
      error: pathResult.success ? null : pathResult.error
    };

    // Log del risultato in formato JSON
    console.log(`[Entity ${entityUid}] Movement Result:`);
    console.log(JSON.stringify(movementResult, null, 2));

    // Disegna il path tramite Pusher (linea rossa con punti al centro dei tile)
    if (pathResult.success && pathResult.path.length > 0) {
      drawPathViaPusher(pathResult.path, currentI, currentJ, targetI, targetJ, tileCoordinates);

      // Avvia il movimento dell'entity lungo il path (400ms per tile): ad ogni
      // step l'entityDraw viene spostato e il testo "I: x - J: y" aggiornato
      moveEntityAlongPath(pathResult.path, currentI, currentJ, tileCoordinates, () => {
        // Questo viene chiamato quando il movimento è completato
        console.log(`[Entity ${entityUid}] Movement along path completed`);
      });
    }

    callback({
      success: pathResult.success,
      movement: movementResult,
      message: pathResult.success ? 'Path calculated successfully' : pathResult.error
    });
  };

  // Flusso principale: 1) Inizializza posizione -> 2) Ottieni walkable ->
  // 3) Ottieni le coordinate (pixel) dei tile -> 4) Calcola il percorso
  initializePosition((posResult) => {
    if (!posResult.success) {
      callback({ success: false, error: 'Position initialization failed' });
      return;
    }

    console.log(`[Entity ${entityUid}] Requesting walkable array from map container...`);

    // Ottieni l'array walkable dal map container via WebSocket
    getWalkableFromMap((walkableResult) => {
      if (!walkableResult.success) {
        console.error(`[Entity ${entityUid}] ⛔ Failed to get walkable array: ${walkableResult.error}`);
        callback({ success: false, error: `Failed to get walkable array: ${walkableResult.error}` });
        return;
      }

      // Subito dopo il walkable: stessa cosa con le coordinate (pixel) dei tile,
      // usate per disegnare i punti/linee del path e per spostare l'entityDraw
      console.log(`[Entity ${entityUid}] Requesting tile coordinates from map container...`);

      getTileCoordinatesFromMap((coordinatesResult) => {
        let tileCoordinates = null;

        if (coordinatesResult.success) {
          tileCoordinates = coordinatesResult.tile_coordinates;
          const dimensions = coordinatesResult.dimensions;
          console.log(`[Entity ${entityUid}] Received tile coordinates: ${dimensions ? `${dimensions.rows}x${dimensions.cols}` : 'n/a'}`);
        } else {
          // Il movimento prosegue comunque: senza coordinate si usa la griglia teorica
          console.error(`[Entity ${entityUid}] ⚠️ Failed to get tile coordinates: ${coordinatesResult.error}`);
        }

        // Esegui il movimento con l'array walkable e le coordinate ottenute
        executeMovementWithWalkable(
          posResult.tile_i,
          posResult.tile_j,
          walkableResult.tile_walkable,
          walkableResult.dimensions,
          tileCoordinates
        );
      });
    });
  });
}

// Start flow: eseguito solo quando lo script viene avviato direttamente
// (node index.js dentro il container). Importandolo come modulo (es. nei
// test) il login non parte automaticamente.
if (require.main === module) {
  performLogin();
}

module.exports = {
  getWalkableFromMap,
  getTileCoordinatesFromMap,
  getTileCenter,
  buildEntityDrawMoveItems,
  moveEntityDrawBetweenTiles,
  updateEntityPositionOnApi,
  triggerDivision,
  findPathBFS,
  performMovement,
  performLogin,
  ensureSession,
  resolveReverbHost,
  playerId,
};