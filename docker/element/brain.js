// brain.js — esecuzione brain nel container element
// Invocato dal comando websocket 'execute-brain' di index.js.

const http = require('http');
const { URL } = require('url');
const Pusher = require('pusher');
const WebSocket = require('ws');
const fs = require('fs');

// Configurazione Pusher (stesso pattern del container entity)
function isRunningInDocker() {
  try { return fs.existsSync('/.dockerenv'); } catch (e) { return false; }
}
function resolveReverbHost(rawHost) {
  if (isRunningInDocker() && (rawHost === 'localhost' || rawHost === '0.0.0.0')) {
    return process.env.DOCKER_HOST_IP || '127.0.0.1';
  }
  return rawHost;
}
const reverbScheme = process.env.REVERB_SCHEME || 'http';
const pusher = new Pusher({
  appId: process.env.REVERB_APP_ID || 'game',
  key: process.env.REVERB_APP_KEY || 'game-key',
  secret: process.env.REVERB_APP_SECRET || 'game-secret',
  host: resolveReverbHost(process.env.REVERB_HOST || 'localhost'),
  port: process.env.REVERB_PORT || '8081',
  scheme: reverbScheme,
  useTLS: reverbScheme === 'https',
});

// Geometria mappa (allineata a Helper::TILE_SIZE / MAP_START_X/Y)
const TILE_SIZE = parseInt(process.env.TILE_SIZE || '40', 10);
const MAP_START_X = parseInt(process.env.MAP_START_X || '0', 10);
const MAP_START_Y = parseInt(process.env.MAP_START_Y || '80', 10);
const MAP_SCROLL_GROUP = process.env.MAP_SCROLL_GROUP || 'map_main';
// Z-index come entity: path rosso a 9000, elemento sopra il path (9500)
const PATH_Z_INDEX = parseInt(process.env.PATH_Z_INDEX || '9000', 10);
const ELEMENT_Z_INDEX = parseInt(process.env.ELEMENT_Z_INDEX || '9500', 10);

// Tipi neurone (App\Models\Neuron): passati dal backend via env
const NEURON_TYPE_DETECTION = process.env.NEURON_TYPE_DETECTION || 'detection';
const NEURON_TYPE_PATH = process.env.NEURON_TYPE_PATH || 'path';
const NEURON_TYPE_ATTACK = process.env.NEURON_TYPE_ATTACK || 'attack';
const NEURON_TYPE_MOVEMENT = process.env.NEURON_TYPE_MOVEMENT || 'movement';
const NEURON_TYPE_START = process.env.NEURON_TYPE_START || 'start';
const NEURON_TYPE_END = process.env.NEURON_TYPE_END || 'end';
const NEURON_TYPE_READ_CHIMICAL_ELEMENT = process.env.NEURON_TYPE_READ_CHIMICAL_ELEMENT || 'read_chimical_element';
const NEURON_TYPE_READ_GENE = process.env.NEURON_TYPE_READ_GENE || 'read_gene';
const NEURON_TYPE_MAX_VALUE_GENE = process.env.NEURON_TYPE_MAX_VALUE_GENE || 'max_value_gene';
const NEURON_TYPE_CONSUME = process.env.NEURON_TYPE_CONSUME || 'consume';
// Condition 'default' del neurone read_chimical_element (NeuronLink::DEFAULT_CHIMICAL_ELEMENT)
const NEURON_CONDITION_DEFAULT_CHIMICAL_ELEMENT = process.env.NEURON_CONDITION_DEFAULT_CHIMICAL_ELEMENT || 'default_chimical_element';
// Condition 'trigger' dei link sequenziali (NeuronLink::PORT_TRIGGER)
const NEURON_CONDITION_TRIGGER = process.env.NEURON_CONDITION_TRIGGER || 'trigger';
// Uscite del neurone detection (NeuronLink::PORT_DETECTION_SUCCESS/FAILURE)
const NEURON_CONDITION_DETECTION_SUCCESS = process.env.NEURON_CONDITION_DETECTION_SUCCESS || 'success_detection';
const NEURON_CONDITION_DETECTION_FAILURE = process.env.NEURON_CONDITION_DETECTION_FAILURE || 'failure_detection';
// Condition di uscita del neurone max_value_gene (Neuron::MAX_VALUE_GENE_YES/NO)
const NEURON_MAX_VALUE_GENE_YES = 'yes';
const NEURON_MAX_VALUE_GENE_NO = 'no';

// requestId dell'ultimo path disegnato (per poterlo cancellare, come entity)
let lastPathRequestId = null;
// Ultima posizione persistita sul DB: evita chiamate ripetute (come entity)
let lastPersistedTileI = null;
let lastPersistedTileJ = null;

// Accesso al map container via ws-gateway / direct (stesso pattern entity)
const wsGatewayHost = process.env.WS_GATEWAY_HOST || '127.0.0.1';
const wsGatewayPort = process.env.WS_GATEWAY_PORT || 9001;
const mapWsPort = process.env.MAP_WS_PORT || 8080;
const mapDirectHost = process.env.MAP_DIRECT_HOST || '127.0.0.1';
const mapDirectPort = process.env.MAP_DIRECT_PORT || 8080;
const WALKABLE_RESPONSE_TIMEOUT_MS = parseInt(process.env.WALKABLE_RESPONSE_TIMEOUT_MS || '5000', 10);
const WALKABLE_RETRY_DELAY_MS = parseInt(process.env.WALKABLE_RETRY_DELAY_MS || '1000', 10);
// Intervallo tra un tile e l'altro nell'animazione del movimento (entity: 400ms)
const MOVE_INTERVAL_MS = parseInt(process.env.MOVE_INTERVAL_MS || '400', 10);

/**
 * Esegue il brain per lo schedule indicato.
 * WIP: log -> fetch percorsi possibili -> marcatura finale via API.
 *
 * @param {number} brainScheduleId - id della brain_schedule da eseguire
 * @param {object} context - contesto del container (elementHasPositionId,
 *                           backendUrl, getSessionCookie, getXsrfToken)
 */
async function executeBrain(brainScheduleId, context = {}) {
    const ehpLabel = context.elementHasPositionId ? ` (ehp: ${context.elementHasPositionId})` : '';
    console.log(`[Brain] executeBrain — brain_schedule_id: ${brainScheduleId}${ehpLabel}`);

    const pathsJson = await fetchBrainPaths(brainScheduleId, context);
    console.log(`[Brain] brain_flow/paths (brain_schedule_id: ${brainScheduleId}):`, JSON.stringify(pathsJson));

    // Se uno step lancia (es. detection su dati malformati) lo schedule deve
    // comunque chiudersi: altrimenti resta in_progress -> "Step is still
    // running" per sempre e il neurone resta attivo.
    try {
        await executeNeuronSteps(pathsJson, context);
    } catch (error) {
        console.error(`[Brain] executeNeuronSteps error (brain_schedule_id: ${brainScheduleId}): ${error.message}`);
    }

    try {
        await finishBrainSchedule(brainScheduleId, context);
    } catch (error) {
        console.error(`[Brain] finishBrainSchedule error (brain_schedule_id: ${brainScheduleId}): ${error.message}`);
    }
}

/**
 * Gira tutti gli step di tutti i path: per ogni neurone
 * attiva -> esegue l'azione del suo tipo -> disattiva -> prossimo.
 */
async function executeNeuronSteps(pathsJson, context) {
    const circuits = Array.isArray(pathsJson && pathsJson.circuits) ? pathsJson.circuits : [];
    // Flat di tutti i path: serve per risolvere il salto verso un nuovo
    // circuito quando un path termina con END.
    const allPaths = circuits.flatMap((circuit) => Array.isArray(circuit.paths) ? circuit.paths : []);

    // Posizione corrente: letta live a ogni step via ensureElementPosition
    // (lastPersistedTileI/J aggiornate dopo ogni movimento; al primo uso
    // vengono seedate dall'API con la posizione reale su DB).

    // neurone id -> step processato (come processedNeuronsById del runner:
    // serve a passare gene_value dal read_gene al max_value_gene successivo)
    const processedByNeuronId = new Map();

    // Tra gli N path enumerati uno solo per circuito è quello effettivamente
    // eseguito: il primo che raggiunge un neurone END viene marcato used=true
    // (chiave: element_has_position_neuron_circuit_id del path marcato).
    const usedCircuits = new Set();

    for (const circuit of circuits) {
        const circuitPaths = Array.isArray(circuit.paths) ? circuit.paths : [];
        for (const path of circuitPaths) {
            const steps = Array.isArray(path.steps) ? path.steps : [];

            // Stile interpreter: actualNeuron è lo step corrente; al punto 5 il
            // path viene "aggiornato" risolvendo a runtime lo step successivo
            // tramite il link uscente dal neurone appena eseguito.
            const visited = new Set();
            let currentSteps = steps;
            let actualNeuron = steps.find((s) => !s.condition) || steps[0] || null;
        while (actualNeuron) {
            const neuronId = actualNeuron.element_has_position_neuron_id;
            if (!neuronId || visited.has(neuronId)) {
                break;
            }
            visited.add(neuronId);

            // 1) attiva neurone (solo DB) + update border via pusher
            await postJson('/api/auth/game/brain_flow/neuron_state', {
                element_has_position_neuron_id: neuronId,
                active: true,
            }, context);
            await updateNeuronBorder(neuronId, '0x00FF00', context);

            // 2) azione per tipo di neurone
            const neuronType = actualNeuron.neuron && actualNeuron.neuron.information ? actualNeuron.neuron.information.type : null;
            switch (neuronType) {
                case NEURON_TYPE_MOVEMENT: {
                    // 3) muovi di una cella a caso entro radius (scelta lato container)
                    const moveResult = await executeMovementNeuron(neuronId, context);
                    console.log(`[Brain] move (neuron ${neuronId}):`, JSON.stringify(moveResult));
                    break;
                }
                case NEURON_TYPE_READ_CHIMICAL_ELEMENT: {
                    // 3) leggi il chimical element dai chimical_elements del
                    // container (valore usato al punto 5 per scegliere il link)
                    const value = executeReadChimicalElementNeuron(actualNeuron, context);
                    console.log(`[Brain] read_chimical_element (neuron ${neuronId}): value=${value}`);
                    break;
                }
                case NEURON_TYPE_READ_GENE: {
                    // 3) leggi il valore del gene dai genes del container
                    // (stesso dato del command ws 'get_genes', come nel runner)
                    const value = executeReadGeneNeuron(actualNeuron, context);
                    console.log(`[Brain] read_gene (neuron ${neuronId}): value=${value}`);
                    break;
                }
                case NEURON_TYPE_MAX_VALUE_GENE: {
                    // 3) confronta il gene_value in ingresso (dal neurone
                    // sorgente) con max+modifier dell'info -> yes/no al punto 5
                    const result = executeMaxValueGeneNeuron(actualNeuron, context, processedByNeuronId);
                    console.log(`[Brain] max_value_gene (neuron ${neuronId}): result=${result}`);
                    break;
                }
                case NEURON_TYPE_DETECTION: {
                    // 3) scan delle tile entro range dal map container: se
                    // c'è un match -> "(i,j)" su detection_result (lo usa il
                    // prossimo neurone, es. path); null -> failure al punto 5
                    const result = await executeDetectionNeuron(actualNeuron, context, await ensureElementPosition(context));
                    console.log(`[Brain] detection (neuron ${neuronId}): result=${result}`);
                    break;
                }
                case NEURON_TYPE_PATH: {
                    // 3) muove l'elemento verso la tile del detection_result
                    // prodotto dal neurone sorgente (read del runner)
                    await executePathNeuron(actualNeuron, context, processedByNeuronId, await ensureElementPosition(context));
                    break;
                }
                case NEURON_TYPE_ATTACK: {
                    // 3) cerca un'entity nelle 8 celle adiacenti e chiama
                    // l'API attack; se uccisa inoltra gli items di clear
                    await executeAttackNeuron(actualNeuron, context, await ensureElementPosition(context));
                    break;
                }
                case NEURON_TYPE_CONSUME: {
                    // 3) consuma l'elemento vivo sulla stessa tile:
                    // chiamata API + inoltro items (clear + reward code)
                    await executeConsumeNeuron(actualNeuron, context);
                    break;
                }
                case NEURON_TYPE_END: {
                    // 3) il flusso ha raggiunto un END: marca used=true sul
                    // path effettivamente eseguito (quello di currentSteps; dopo
                    // un salto cross-circuit è il path di destinazione). Solo il
                    // primo END raggiunto marca il path del suo circuito: un
                    // solo path usato per circuito.
                    const usedPath = allPaths.find((p) => p.steps === currentSteps)
                        || allPaths.find((p) => Array.isArray(p.steps)
                            && p.steps.some((s) => Number(s.element_has_position_neuron_id) === Number(neuronId)))
                        || path;
                    const usedCircuitId = usedPath
                        ? (usedPath.element_has_position_neuron_circuit_id ?? circuit.element_has_position_neuron_circuit_id)
                        : null;
                    if (usedPath && usedPath.id && !usedCircuits.has(usedCircuitId)) {
                        console.log(`[Brain] end (neuron ${neuronId}): path ${usedPath.id} (circuit ${usedCircuitId}) -> used=true`);
                        await postJson('/api/auth/game/brain_flow/path_used', {
                            brain_schedule_path_id: usedPath.id,
                        }, context);
                        usedCircuits.add(usedCircuitId);
                    }
                    break;
                }
                default:
                    break;
            }

            // 4) disattiva neurone (solo DB) + update border via pusher
            await postJson('/api/auth/game/brain_flow/neuron_state', {
                element_has_position_neuron_id: neuronId,
                active: false,
            }, context);
            await updateNeuronBorder(neuronId, '0x000000', context);

            // Registra lo step processato: i neuroni successivi (es.
            // max_value_gene) leggono i valori prodotti (gene_value).
            processedByNeuronId.set(neuronId, actualNeuron);

            // 5) prossimo neurone: segui SOLO il link con condition 'trigger'
            // uscente dal neurone corrente (start/begin: 'trigger'; movement:
            // 'trigger'). Se non esiste nel path corrente (END), può puntare a
            // un neurone di un altro circuito -> entra in quel path.
            const resolved = resolveNextNeuron(currentSteps, allPaths, neuronId, actualNeuron);
            if (!resolved) {
                break;
            }
            actualNeuron = resolved.step;
            currentSteps = resolved.steps;
            }
        }
    }
}

/**
 * Risolve lo step successivo di `actualNeuron` con controlli stringenti:
 * il neurone corrente segue SOLO il link con la condition prevista per il
 * suo tipo (start -> 'trigger'; movement -> 'trigger'), nessun fallback
 * su altre condition.
 * 1) dentro il path corrente: step raggiunto dal link con quella condition;
 * 2) cross-circuit (END): tra gli outgoing_links cerca un link con la stessa
 *    condition verso un neurone di un altro circuito e entra in quel path.
 * @returns {{step:object, steps:Array}|null}
 */
const REQUIRED_NEXT_CONDITION_BY_TYPE = {
    [NEURON_TYPE_START]: NEURON_CONDITION_TRIGGER,
    [NEURON_TYPE_MOVEMENT]: NEURON_CONDITION_TRIGGER,
    [NEURON_TYPE_READ_GENE]: NEURON_CONDITION_TRIGGER,
    [NEURON_TYPE_PATH]: NEURON_CONDITION_TRIGGER,
};

function resolveNextNeuron(currentSteps, allPaths, neuronId, actualNeuron) {
    const neuronType = actualNeuron.neuron && actualNeuron.neuron.information
        ? actualNeuron.neuron.information.type
        : null;
    // read_chimical_element: il prossimo neurone dipende dal valore letto
    // (range min/max sui link + link default), come nel runner.
    if (neuronType === NEURON_TYPE_READ_CHIMICAL_ELEMENT) {
        return resolveChemicalNextNeuron(currentSteps, allPaths, neuronId, actualNeuron);
    }

    // detection: link 'success_detection' se detection_result != null
    // (porta la coordinata al prossimo neurone), 'failure_detection'
    // altrimenti (avanza senza valore), come nel runner.
    if (neuronType === NEURON_TYPE_DETECTION) {
        return resolveDetectionNextNeuron(currentSteps, allPaths, neuronId, actualNeuron);
    }

    // max_value_gene: link 'yes'/'no' in base al risultato del check;
    // per gli altri tipi regola stringente ('trigger'), niente 'main'.
    const requiredCondition = neuronType === NEURON_TYPE_MAX_VALUE_GENE
        ? (actualNeuron.gene_max_value_result ? NEURON_MAX_VALUE_GENE_YES : NEURON_MAX_VALUE_GENE_NO)
        : (REQUIRED_NEXT_CONDITION_BY_TYPE[neuronType] || NEURON_CONDITION_TRIGGER);

    const next = findNextStepByLink(currentSteps, neuronId, requiredCondition);
    if (next) {
        return { step: next, steps: currentSteps };
    }

    const links = outgoingLinksOf(actualNeuron);
    for (const link of links) {
        const condition = linkCondition(link);
        if (condition !== requiredCondition) {
            continue;
        }
        const toId = link.to_element_has_position_neuron_id;
        if (!toId) {
            continue;
        }
        const hit = findStepInPaths(allPaths, toId);
        if (hit) {
            return hit;
        }
    }
    return null;
}

/**
 * Prossimo step dopo un neurone read_chimical_element (port di
 * processChemicalElementOutgoingLinks del runner):
 * 1) i link con range (min/max) che contengono il valore letto hanno priorità;
 * 2) se nessun range matcha si usa il link 'default_chimical_element';
 * 3) valore null -> nessun link attivo -> fine percorso.
 * Il range arriva da condition_order.rule_chimical_element_detail, altrimenti
 * si parsa la condition testuale "[min/max]" / "[min, max]".
 * @returns {{step:object, steps:Array}|null}
 */
function resolveChemicalNextNeuron(currentSteps, allPaths, neuronId, actualNeuron) {
    const value = actualNeuron.chemical_element_value;
    if (value === null || value === undefined) {
        console.log(`[Brain] read_chimical_element (neuron ${neuronId}): value null -> no link attivo`);
        return null;
    }

    let defaultStep = null;   // step 'default_chimical_element' nel path corrente
    let defaultToId = null;   // target del link default cross-circuit

    // 1) Step del path corrente raggiunti dai link uscenti dal neurone.
    for (const step of currentSteps) {
        const link = step.via_link || null;
        if (!link || Number(link.from_element_has_position_neuron_id) !== Number(neuronId)) {
            continue;
        }
        const condition = step.condition || linkCondition(link);
        if (condition === NEURON_CONDITION_DEFAULT_CHIMICAL_ELEMENT) {
            if (!defaultStep) {
                defaultStep = step;
            }
            continue;
        }
        const range = linkRange(link) || parseConditionRange(condition);
        if (range && value >= range.min && value <= range.max) {
            return { step, steps: currentSteps };
        }
    }

    // 2) Cross-circuit: outgoing_links del neurone verso altri circuiti.
    for (const link of outgoingLinksOf(actualNeuron)) {
        const condition = linkCondition(link);
        const toId = link.to_element_has_position_neuron_id;
        if (condition === NEURON_CONDITION_DEFAULT_CHIMICAL_ELEMENT) {
            if (!defaultToId && toId) {
                defaultToId = toId;
            }
            continue;
        }
        const range = linkRange(link) || parseConditionRange(condition);
        if (range && toId && value >= range.min && value <= range.max) {
            const hit = findStepInPaths(allPaths, toId);
            if (hit) {
                return hit;
            }
        }
    }

    // Nessun range matcha: link default (prima nel path, poi cross-circuit).
    if (defaultStep) {
        return { step: defaultStep, steps: currentSteps };
    }
    if (defaultToId) {
        return findStepInPaths(allPaths, defaultToId);
    }
    return null;
}

/**
 * Legge il valore del chimical element indicato dalla rule del neurone dai
 * chimical_elements dell'elemento (stesso dato del command ws
 * 'get_chimical_elements' del container, come nel runner).
 * Il valore è salvato su actualNeuron.chemical_element_value e usato al
 * punto 5 per scegliere il link uscente.
 */
function executeReadChimicalElementNeuron(actualNeuron, context) {
    const neuronId = actualNeuron.element_has_position_neuron_id;
    const info = (actualNeuron.neuron && actualNeuron.neuron.information) ? actualNeuron.neuron.information : {};
    const ruleId = Number(info.element_has_position_rule_chimical_element_id || 0);

    const setValue = (value) => {
        actualNeuron.chemical_element_value = value;
        return value;
    };

    if (ruleId <= 0) {
        console.log(`[Brain] ReadChemical (neuron ${neuronId}): no rule_id`);
        return setValue(null);
    }

    // Rule -> quale chimical element cercare (id + tipo), come nel runner.
    const ruleElement = actualNeuron.neuron.chemical_rule || null;
    if (!ruleElement) {
        console.log(`[Brain] ReadChemical (neuron ${neuronId}): rule element not found`, ruleId);
        return setValue(null);
    }

    let expectedId = null;
    let expectedType = null;
    if (ruleElement.chimical_element_id !== null && ruleElement.chimical_element_id !== undefined) {
        expectedId = Number(ruleElement.chimical_element_id);
        expectedType = 'chimical_element';
    } else if (ruleElement.complex_chimical_element_id !== null && ruleElement.complex_chimical_element_id !== undefined) {
        expectedId = Number(ruleElement.complex_chimical_element_id);
        expectedType = 'complex_chimical_element';
    }
    if (!expectedId) {
        console.log(`[Brain] ReadChemical (neuron ${neuronId}): rule ${ruleId} senza chimical/complex id`);
        return setValue(null);
    }

    const chimicalElements = typeof context.getChimicalElements === 'function'
        ? (context.getChimicalElements() || [])
        : [];

    // Cerca l'elemento atteso nella lista dell'elemento (nessuna lettura tile).
    for (const element of chimicalElements) {
        if (!element || typeof element !== 'object') {
            continue;
        }
        const elementType = element.type || '';
        let elementId = null;
        if (elementType === 'chimical_element') {
            elementId = Number(element.chimical_element_id || 0);
        } else if (elementType === 'complex_chimical_element') {
            elementId = Number(element.complex_chimical_element_id || 0);
        }
        if (elementId > 0 && elementId === expectedId && elementType === expectedType) {
            console.log(`[Brain] ReadChemical (neuron ${neuronId}): ${expectedType}#${expectedId} -> ${element.value}`);
            return setValue(Number(element.value || 0));
        }
    }

    console.log(`[Brain] ReadChemical (neuron ${neuronId}): ${expectedType}#${expectedId} non trovato nei chimical_elements`);
    return setValue(null);
}

/**
 * Legge il valore del gene indicato dal neurone dai genes dell'elemento
 * (stesso dato del command ws 'get_genes' del container, come nel runner):
 * information.element_has_position_information_id -> position_information.gene_id
 * -> gene con quell'id nella lista. Il valore è salvato su
 * actualNeuron.gene_value (lo usa il neurone successivo, es. max_value_gene).
 */
function executeReadGeneNeuron(actualNeuron, context) {
    const neuronId = actualNeuron.element_has_position_neuron_id;
    const info = (actualNeuron.neuron && actualNeuron.neuron.information) ? actualNeuron.neuron.information : {};
    const infoId = Number(info.element_has_position_information_id || 0);

    const setValue = (value) => {
        actualNeuron.gene_value = value;
        return value;
    };

    if (infoId <= 0) {
        console.log(`[Brain] ReadGene (neuron ${neuronId}): no element_has_position_information_id`);
        return setValue(null);
    }

    // Relazione positionInformation -> gene_id (ElementHasPositionInformation).
    const positionInformation = actualNeuron.neuron.position_information || null;
    if (!positionInformation) {
        console.log(`[Brain] ReadGene (neuron ${neuronId}): position_information not found`, infoId);
        return setValue(null);
    }

    const geneId = Number(positionInformation.gene_id || 0);
    if (geneId <= 0) {
        console.log(`[Brain] ReadGene (neuron ${neuronId}): no gene_id in position_information`, infoId);
        return setValue(null);
    }

    const genes = typeof context.getGenes === 'function' ? (context.getGenes() || []) : [];
    for (const gene of genes) {
        if (!gene || typeof gene !== 'object') {
            continue;
        }
        if (Number(gene.id || 0) === geneId) {
            const value = gene.value !== null && gene.value !== undefined ? Number(gene.value) : null;
            console.log(`[Brain] ReadGene (neuron ${neuronId}): gene#${geneId} -> ${value}`);
            return setValue(value);
        }
    }

    console.log(`[Brain] ReadGene (neuron ${neuronId}): gene#${geneId} non trovato nei genes`);
    return setValue(null);
}

/**
 * Port di handleMaxValueGeneNeuron del runner: confronta il gene_value in
 * ingresso (prodotto dal neurone sorgente del link, tipicamente read_gene)
 * con max + modifier di position_information -> gene_max_value_result.
 * Al punto 5 il risultato sceglie il link 'yes' (>=) o 'no' (<).
 */
function executeMaxValueGeneNeuron(actualNeuron, context, processedByNeuronId) {
    const neuronId = actualNeuron.element_has_position_neuron_id;
    const info = (actualNeuron.neuron && actualNeuron.neuron.information) ? actualNeuron.neuron.information : {};
    const geneInfoId = Number(info.element_has_position_information_id || 0);

    const setResult = (result) => {
        actualNeuron.gene_max_value_result = result;
        return result;
    };

    if (geneInfoId <= 0) {
        console.log(`[Brain] MaxValueGene (neuron ${neuronId}): no element_has_position_information_id`);
        return setResult(false);
    }

    // Valore in ingresso dal neurone sorgente del link (neuron_from del runner).
    const fromId = Number(actualNeuron.via_link ? actualNeuron.via_link.from_element_has_position_neuron_id : 0);
    const fromStep = fromId > 0 && processedByNeuronId ? (processedByNeuronId.get(fromId) || null) : null;
    const incomingValue = fromStep ? fromStep.gene_value : null;
    if (incomingValue === null || incomingValue === undefined) {
        console.log(`[Brain] MaxValueGene (neuron ${neuronId}): no incoming gene_value (from ${fromId})`);
        return setResult(false);
    }

    // position_information: max + modifier -> max effettivo (come nel runner).
    const positionInformation = actualNeuron.neuron.position_information || null;
    if (!positionInformation) {
        console.log(`[Brain] MaxValueGene (neuron ${neuronId}): position_information not found`, geneInfoId);
        return setResult(false);
    }
    const baseMax = Number(positionInformation.max || 0);
    const modifier = Number(positionInformation.modifier || 0);
    const effectiveMax = baseMax + modifier;
    const value = Number(incomingValue);
    const result = value >= effectiveMax;
    console.log(`[Brain] MaxValueGene (neuron ${neuronId}): ${value} >= ${effectiveMax} (${baseMax}+${modifier}) -> ${result}`);
    return setResult(result);
}

/**
 * Next neuron per detection (port di isLinkActiveFromNeuron del runner):
 * found -> link 'success_detection'/'found'/'main'; not found ->
 * 'failure_detection'. Success porta la posizione al prossimo neurone,
 * failure avanza comunque senza valore.
 */
function resolveDetectionNextNeuron(currentSteps, allPaths, neuronId, actualNeuron) {
    const result = actualNeuron.detection_result;
    const found = typeof result === 'string' && result.trim() !== '';

    const next = findNextStepByDetectionLink(currentSteps, neuronId, found);
    if (next) {
        return { step: next, steps: currentSteps };
    }

    for (const link of outgoingLinksOf(actualNeuron)) {
        if (!detectionConditionMatches(linkCondition(link), found)) {
            continue;
        }
        const toId = link.to_element_has_position_neuron_id || null;
        if (!toId) {
            continue;
        }
        const target = findStepInPaths(allPaths, toId);
        if (target) {
            return target;
        }
    }
    return null;
}

/**
 * Match condition del link: le uniche uscite di detection sono
 * 'success_detection' (NeuronLink::PORT_DETECTION_SUCCESS) e
 * 'failure_detection' (PORT_DETECTION_FAILURE). Null'altro matcha.
 */
function detectionConditionMatches(condition, found) {
    if (condition === NEURON_CONDITION_DETECTION_SUCCESS) {
        return found;
    }
    if (condition === NEURON_CONDITION_DETECTION_FAILURE) {
        return !found;
    }
    return false;
}

function findNextStepByDetectionLink(steps, fromNeuronId, found) {
    return steps.find((s) => {
        const link = s.via_link || null;
        if (!link) {
            return false;
        }
        return Number(link.from_element_has_position_neuron_id) === Number(fromNeuronId)
            && detectionConditionMatches(s.condition || null, found);
    }) || null;
}

/**
 * Port di handleDetectionNeuron + findTargetAroundPosition del runner:
 * scansiona le tile del quadrato (range x range) intorno all'elemento via
 * map container ('get_tile_info', + 'get_map_detail_details' per i target
 * chimici). I match vanno ordinati per distanza Manhattan poi i,j ->
 * "(i,j)" su actualNeuron.detection_result; null se nessun match.
 */
async function executeDetectionNeuron(actualNeuron, context, elementPosition) {
    const neuronId = actualNeuron.element_has_position_neuron_id;
    const info = (actualNeuron.neuron && actualNeuron.neuron.information) ? actualNeuron.neuron.information : {};

    const setResult = (result) => {
        actualNeuron.detection_result = result;
        return result;
    };

    if (!elementPosition) {
        console.log(`[Brain] Detection (neuron ${neuronId}): element_position mancante`);
        return setResult(null);
    }

    let range = Number(info.range !== undefined && info.range !== null ? info.range : (info.radius || 0));
    if (!Number.isFinite(range) || range < 0) {
        range = 0;
    }
    range = Math.floor(range);
    const targetType = String(info.target_type || '');
    const targetElementId = info.target_element_id ? Number(info.target_element_id) : null;
    const chemicalElementId = info.chemical_element_id ? Number(info.chemical_element_id) : null;
    const complexChemicalElementId = info.complex_chemical_element_id ? Number(info.complex_chemical_element_id) : null;
    const isChemicalTarget = targetType === 'chemical_element' || targetType === 'complex_chemical_element';

    const centerI = Number(elementPosition.i);
    const centerJ = Number(elementPosition.j);

    // Come il runner: UNA sessione ws per tutta la scansione (prima la lista
    // delle query, poi le risposte allineate), non una connessione per tile.
    const tiles = [];
    const queries = [];
    for (let i = centerI - range; i <= centerI + range; i++) {
        for (let j = centerJ - range; j <= centerJ + range; j++) {
            if (i < 0 || j < 0) {
                continue;
            }
            tiles.push({ i, j });
            queries.push({ command: 'get_tile_info', params: { tile_i: i, tile_j: j } });
            if (isChemicalTarget) {
                queries.push({ command: 'get_map_detail_details', params: { tile_i: i, tile_j: j } });
            }
        }
    }

    const replies = await requestMapCommands(queries);

    const matches = [];
    let qi = 0;
    for (const tilePos of tiles) {
        const reply = replies[qi++] || null;
        let detail = null;
        if (isChemicalTarget) {
            const chemReply = replies[qi++] || null;
            detail = chemReply ? (chemReply.detail || null) : null;
        }
        try {
            if (isTileMatchingTarget(reply, detail, targetType, targetElementId, context.elementHasPositionUid, chemicalElementId, complexChemicalElementId)) {
                matches.push({ i: tilePos.i, j: tilePos.j, distance: Math.abs(tilePos.i - centerI) + Math.abs(tilePos.j - centerJ) });
            }
        } catch (error) {
            console.error(`[Brain] Detection (neuron ${neuronId}): tile (${tilePos.i},${tilePos.j}) match error: ${error.message}`);
        }
    }

    if (matches.length === 0) {
        console.log(`[Brain] Detection (neuron ${neuronId}): nessun match (type=${targetType})`);
        return setResult(null);
    }

    matches.sort((a, b) => (a.distance - b.distance) || (a.i - b.i) || (a.j - b.j));
    const best = matches[0];
    return setResult(`(${best.i},${best.j})`);
}

/** Port di isTileMatchingTarget del runner. */
function isTileMatchingTarget(reply, detail, targetType, targetElementId, selfElementUid, chemicalElementId, complexChemicalElementId) {
    if (!reply || reply.success !== true) {
        return false;
    }
    const tile = reply.tile;
    if (!tile || typeof tile !== 'object') {
        return false;
    }
    const tileInfo = tile.tile;
    if (!tileInfo || Number(tileInfo.type) !== 1) {
        return false;
    }

    if (targetType === 'entity') {
        return !!tile.entity;
    }

    if (targetType === 'element') {
        const tileElement = tile.element;
        if (!tileElement || typeof tileElement !== 'object') {
            return false;
        }
        if (targetElementId !== null && targetElementId > 0 && Number(tileElement.id || 0) !== targetElementId) {
            return false;
        }
        // Ignora il tile dell'elemento stesso.
        if (tileElement.uid && selfElementUid && String(tileElement.uid) === String(selfElementUid)) {
            return false;
        }
        return true;
    }

    const detailData = (detail && Array.isArray(detail.birth_region_detail_data)) ? detail.birth_region_detail_data : [];

    if (targetType === 'chemical_element') {
        if (!chemicalElementId || chemicalElementId <= 0) {
            return false;
        }
        for (const item of detailData) {
            if (Number(item.quantity || 0) <= 0) {
                continue;
            }
            const ce = parseJsonSafe(item.json_chimical_element);
            if (ce && Number(ce.id || 0) === chemicalElementId) {
                return true;
            }
        }
        return false;
    }

    if (targetType === 'complex_chemical_element') {
        if (!complexChemicalElementId || complexChemicalElementId <= 0) {
            return false;
        }
        for (const item of detailData) {
            if (Number(item.quantity || 0) <= 0) {
                continue;
            }
            const cce = parseJsonSafe(item.json_complex_chimical_element);
            if (cce && Number(cce.id || 0) === complexChemicalElementId) {
                return true;
            }
        }
        return false;
    }

    return false;
}

/**
 * Posizione corrente dell'elemento {i,j}: usa lastPersistedTileI/J (aggiornate
 * dopo ogni movimento via updateElementPositionOnApi). Se ancora null — mai
 * mosso in questa esecuzione — le seeda dalla posizione reale su DB tramite
 * l'API /game/entity/get_position con element_uid (stesso endpoint usato da
 * entity/fetchElementPositionFromApi). Riletta a ogni chiamata: sempre
 * aggiornata dopo movement/path.
 */
async function ensureElementPosition(context) {
    if (lastPersistedTileI !== null && lastPersistedTileJ !== null) {
        return { i: lastPersistedTileI, j: lastPersistedTileJ };
    }
    const pos = await fetchElementPositionFromApi(context);
    if (pos && Number.isFinite(pos.tile_i) && Number.isFinite(pos.tile_j)) {
        lastPersistedTileI = pos.tile_i;
        lastPersistedTileJ = pos.tile_j;
        console.log(`[Brain] Posizione element inizializzata da API: (${pos.tile_i}, ${pos.tile_j})`);
        return { i: lastPersistedTileI, j: lastPersistedTileJ };
    }
    return null;
}

/** GET posizione dell'elemento dal DB via API (element_uid). */
function fetchElementPositionFromApi(context) {
    if (!context.elementHasPositionUid) {
        return Promise.resolve(null);
    }
    return postJson('/api/auth/game/entity/get_position', {
        element_uid: context.elementHasPositionUid,
    }, context).then((response) => {
        if (response && response.success) {
            return { tile_i: Number(response.tile_i), tile_j: Number(response.tile_j) };
        }
        return null;
    });
}

/** JSON.parse safe: non oggetto/stringa malformata -> null. */
function parseJsonSafe(value) {
    if (value === null || typeof value !== 'string') {
        return value;
    }
    try {
        return JSON.parse(value);
    } catch (e) {
        return null;
    }
}

/**
 * Port di handlePathNeuron del runner: legge il detection_result del neurone
 * sorgente (neuron_from) e muove l'elemento verso quel tile (BFS walkable,
 * disegno path rosso, movimento tile per tile, persistenza posizione finale).
 * Senza detection_result o path vuoto non fa nulla e il flusso prosegue.
 */
async function executePathNeuron(actualNeuron, context, processedByNeuronId, elementPosition) {
    const neuronId = actualNeuron.element_has_position_neuron_id;
    const info = (actualNeuron.neuron && actualNeuron.neuron.information) ? actualNeuron.neuron.information : {};

    const fromId = Number(actualNeuron.via_link ? actualNeuron.via_link.from_element_has_position_neuron_id : 0);
    const fromStep = fromId > 0 && processedByNeuronId ? (processedByNeuronId.get(fromId) || null) : null;
    const to = parseCoordinateString(fromStep ? fromStep.detection_result : null);
    if (!to) {
        console.log(`[Brain] Path (neuron ${neuronId}): no detection_result dal neurone sorgente (from ${fromId})`);
        return;
    }
    if (!elementPosition) {
        console.log(`[Brain] Path (neuron ${neuronId}): element_position mancante`);
        return;
    }
    const from = { i: Number(elementPosition.i), j: Number(elementPosition.j) };

    const coordinatesResult = await getTileCoordinatesFromMap();
    const tileCoordinates = coordinatesResult && coordinatesResult.success ? coordinatesResult.tile_coordinates : null;
    const walkableResult = await getWalkableFromMap();
    const tileWalkable = walkableResult && walkableResult.success ? walkableResult.tile_walkable : null;
    if (!tileWalkable) {
        console.log(`[Brain] Path (neuron ${neuronId}): walkable non disponibile`);
        return;
    }

    const pathResult = findPathBFS(tileWalkable, from.i, from.j, to.i, to.j);
    let path = (pathResult && pathResult.success) ? pathResult.path : null;
    if (!path || path.length === 0) {
        console.log(`[Brain] Path (neuron ${neuronId}): nessun path verso (${to.i},${to.j})`);
        return;
    }

    // stop_before_target (default true): fermati un tile prima del target.
    const stopBeforeTarget = info.stop_before_target !== false && info.stop_before_target !== 0 && info.stop_before_target !== '0';
    if (stopBeforeTarget && path.length > 1) {
        path = path.slice(0, -1);
    }
    if (path.length === 0) {
        return;
    }

    const target = path[path.length - 1];
    drawElementPathViaPusher(path, from.i, from.j, target.i, target.j, tileCoordinates, context);
    await new Promise((resolve) => {
        moveElementAlongPath(path, from.i, from.j, tileCoordinates, context, resolve);
    });
}

/** Port di parseCoordinateString del runner: "(i,j)" -> {i,j} o null. */
function parseCoordinateString(value) {
    const match = typeof value === 'string' ? value.trim().match(/^\(\s*(\d+)\s*,\s*(\d+)\s*\)$/) : null;
    if (!match) {
        return null;
    }
    return { i: Number(match[1]), j: Number(match[2]) };
}

/** Condition del link (condition_order.condition, fallback link.condition). */
function linkCondition(link) {
    return link.condition
        || (link.condition_order ? link.condition_order.condition : null)
        || null;
}

/** Range {min,max} strutturato dal rule_chimical_element_detail del link. */
function linkRange(link) {
    const detail = link.condition_order ? (link.condition_order.rule_chimical_element_detail || null) : null;
    if (detail && detail.min !== null && detail.min !== undefined && detail.max !== null && detail.max !== undefined) {
        return { min: Number(detail.min), max: Number(detail.max) };
    }
    return null;
}

function outgoingLinksOf(actualNeuron) {
    return actualNeuron.neuron && Array.isArray(actualNeuron.neuron.outgoing_links)
        ? actualNeuron.neuron.outgoing_links
        : [];
}

/**
 * Port di parseConditionRange del runner: "[min/max]" o "[min, max]" ->
 * {min,max}, null se non parsabile.
 */
function parseConditionRange(condition) {
    if (!condition || typeof condition !== 'string') {
        return null;
    }
    const cleaned = condition.trim().replace(/^[\[\]\s]+|[\[\]\s]+$/g, '');
    const parts = cleaned.includes(',') ? cleaned.split(',') : cleaned.split('/');
    if (parts.length !== 2) {
        return null;
    }
    const min = Number(parts[0].trim());
    const max = Number(parts[1].trim());
    if (Number.isNaN(min) || Number.isNaN(max)) {
        return null;
    }
    return { min, max };
}

/**
 * Cerca lo step di ingresso di un neurone in tutti i path: prima un root
 * (condition null) di un circuito, poi qualsiasi step con quel neuron id.
 */
function findStepInPaths(allPaths, neuronId) {
    for (const path of allPaths) {
        const steps = Array.isArray(path.steps) ? path.steps : [];
        const root = steps.find((s) => !s.condition && Number(s.element_has_position_neuron_id) === Number(neuronId));
        if (root) {
            return { step: root, steps };
        }
    }
    for (const path of allPaths) {
        const steps = Array.isArray(path.steps) ? path.steps : [];
        const step = steps.find((s) => Number(s.element_has_position_neuron_id) === Number(neuronId));
        if (step) {
            return { step, steps };
        }
    }
    return null;
}

/**
 * Trova lo step raggiunto dal link in uscita da `fromNeuronId` con la
 * `condition` data (es. 'trigger'): match su via_link.from_..._neuron_id
 * e sulla condition dello step.
 */
function findNextStepByLink(steps, fromNeuronId, condition) {
    return steps.find((s) => {
        const link = s.via_link || null;
        if (!link) {
            return false;
        }
        return Number(link.from_element_has_position_neuron_id) === Number(fromNeuronId)
            && (s.condition || null) === condition;
    }) || null;
}

/**
 * Neurone attack: scansiona le 8 celle intorno all'elemento (get_tile_info
 * come il detection con range 1). Prima entity trovata -> POST
 * brain_flow/attack con i geni configurati sul neurone. Se entity_killed
 * inoltra gli items di clear al frontend via draw_interface (stesso
 * pattern del container entity dopo attackElement).
 */
async function executeAttackNeuron(actualNeuron, context, elementPosition) {
    const neuronId = actualNeuron.element_has_position_neuron_id;
    const info = (actualNeuron.neuron && actualNeuron.neuron.information) ? actualNeuron.neuron.information : {};

    if (!elementPosition) {
        console.log(`[Brain] attack (neuron ${neuronId}): element_position mancante`);
        return;
    }

    const centerI = Number(elementPosition.i);
    const centerJ = Number(elementPosition.j);

    // 1) scan delle 8 celle adiacenti (una sola sessione ws, come detection)
    const tiles = [];
    const queries = [];
    for (let i = centerI - 1; i <= centerI + 1; i++) {
        for (let j = centerJ - 1; j <= centerJ + 1; j++) {
            if (i === centerI && j === centerJ) {
                continue;
            }
            if (i < 0 || j < 0) {
                continue;
            }
            tiles.push({ i, j });
            queries.push({ command: 'get_tile_info', params: { tile_i: i, tile_j: j } });
        }
    }

    const replies = await requestMapCommands(queries);

    const matches = [];
    for (let k = 0; k < tiles.length; k++) {
        const reply = replies[k] || null;
        const tile = reply && reply.tile ? reply.tile : null;
        if (tile && tile.entity) {
            matches.push({ i: tiles[k].i, j: tiles[k].j, distance: Math.abs(tiles[k].i - centerI) + Math.abs(tiles[k].j - centerJ) });
        }
    }

    if (matches.length === 0) {
        console.log(`[Brain] attack (neuron ${neuronId}): nessuna entity nelle 8 celle intorno a (${centerI},${centerJ})`);
        return;
    }

    matches.sort((a, b) => (a.distance - b.distance) || (a.i - b.i) || (a.j - b.j));
    const target = matches[0];

    // 2) chiamata API attack: il backend risolve l'entity viva sulla tile
    const response = await postJson('/api/auth/game/brain_flow/attack', {
        element_has_position_id: context.elementHasPositionId,
        tile_i: target.i,
        tile_j: target.j,
        gene_attack_id: info.gene_attack_id ? Number(info.gene_attack_id) : null,
        gene_life_id: info.gene_life_id ? Number(info.gene_life_id) : null,
    }, context);

    if (!response || response.success !== true) {
        console.error(`[Brain] attack (neuron ${neuronId}): API fallita su tile (${target.i},${target.j}): ${response && response.message ? response.message : 'no response'}`);
        return;
    }

    console.log(`[Brain] attack (neuron ${neuronId}): entity ${response.entity_uid} damage=${response.damage} new_health=${response.new_health} killed=${response.entity_killed}`);

    // 3) entity uccisa -> inoltra gli items di clear al frontend (come entity)
    if (response.entity_killed === true && Array.isArray(response.items) && response.items.length > 0) {
        const requestId = `attack_clear_${Date.now()}_${Math.floor(Math.random() * 100000)}`;
        await sendDrawInterface(response.items, requestId, context);
    }

    // 4) dopo l'attacco: movimento random entro raggio 3 (path rosso +
    // movimento tile per tile + update posizione, come il neurone movement).
    await executeMovementNeuron(neuronId, context, 3);
}

/**
 * Neurone consume: l'elemento consuma un ElementHasPosition vivo sulla
 * stessa tile. POST brain_flow/consume (il target è risolto lato backend)
 * e inoltro degli items (clear del target + reward code) via draw_interface.
 * Nessun movimento dopo il consumo.
 */
async function executeConsumeNeuron(actualNeuron, context) {
    const neuronId = actualNeuron.element_has_position_neuron_id;

    const response = await postJson('/api/auth/game/brain_flow/consume', {
        element_has_position_id: context.elementHasPositionId,
    }, context);

    if (!response || response.success !== true) {
        console.error(`[Brain] consume (neuron ${neuronId}): API fallita: ${response && response.message ? response.message : 'no response'}`);
        return;
    }

    console.log(`[Brain] consume (neuron ${neuronId}): consumed ${response.target_uid} (element ${response.target_element_id})`);

    if (Array.isArray(response.items) && response.items.length > 0) {
        const requestId = `consume_draw_${Date.now()}_${Math.floor(Math.random() * 100000)}`;
        await sendDrawInterface(response.items, requestId, context);
    }
}

/**
 * Neurone movement (stessa logica del container entity):
 * move_candidates -> scelta random -> walkable dal map -> BFS path ->
 * movimento tile per tile lungo il path (entity_movement + update per tile).
 */
async function executeMovementNeuron(neuronId, context, radiusOverride) {
    const payload = {
        element_has_position_neuron_id: neuronId,
    };
    // Radius esplicito (es. movimento post-attack) -> override lato API.
    if (Number(radiusOverride) > 0) {
        payload.radius = Number(radiusOverride);
    }

    const candidatesJson = await postJson('/api/auth/game/brain_flow/move_candidates', payload, context);

    const candidates = candidatesJson && Array.isArray(candidatesJson.candidates) ? candidatesJson.candidates : [];
    if (candidates.length === 0) {
        console.log(`[Brain] move (neuron ${neuronId}): nessuna cella disponibile`);
        return null;
    }

    const target = candidates[Math.floor(Math.random() * candidates.length)];
    const from = candidatesJson && candidatesJson.from ? candidatesJson.from : null;
    console.log(`[Brain] move (neuron ${neuronId}): ${candidates.length} celle, scelta (${target.i},${target.j})`);

    if (!from) {
        // Posizione corrente sconosciuta: salto diretto (un solo update).
        await sendDrawInterface(buildMoveItems(context.elementHasPositionUid, null, target, null), 'brain_move_' + Date.now(), context);
        await updateElementPositionOnApi(target.i, target.j, context);
        return;
    }

    // Come entity: prima le coordinate pixel dei tile, poi la matrice walkable.
    const coordinatesResult = await getTileCoordinatesFromMap();
    const tileCoordinates = coordinatesResult && coordinatesResult.success ? coordinatesResult.tile_coordinates : null;

    const walkableResult = await getWalkableFromMap();
    const tileWalkable = walkableResult && walkableResult.success ? walkableResult.tile_walkable : null;

    let path = null;
    if (tileWalkable) {
        const pathResult = findPathBFS(tileWalkable, from.i, from.j, target.i, target.j);
        if (pathResult && pathResult.success && pathResult.path.length > 0) {
            path = pathResult.path;
        }
    }

    if (!path) {
        // Map non raggiungibile o nessun path: fallback salto diretto.
        await sendDrawInterface(buildMoveItems(context.elementHasPositionUid, from, target, tileCoordinates), 'brain_move_' + Date.now(), context);
        await updateElementPositionOnApi(target.i, target.j, context);
        return;
    }

    // Disegna il path rosso tramite Pusher (linea + punti al centro dei tile),
    // come drawPathViaPusher di entity.
    drawElementPathViaPusher(path, from.i, from.j, target.i, target.j, tileCoordinates, context);

    // Stessa firma di moveEntityAlongPath: callback chiamata a movimento finito.
    await new Promise((resolve) => {
        moveElementAlongPath(path, from.i, from.j, tileCoordinates, context, resolve);
    });
}

/**
 * Port di moveEntityAlongPath (entity/index.js): un trigger 'entity_movement'
 * con tutti gli step, poi un draw_interface per tile via setTimeout a
 * intervalli di MOVE_INTERVAL_MS (400ms). Alla fine chiama `callback`.
 */
function moveElementAlongPath(path, startI, startJ, tileCoordinates, context, callback) {
    const elementUid = context.elementHasPositionUid;
    if (!path || path.length === 0) {
        console.log('[Brain] No path to move along');
        if (callback) callback();
        return;
    }

    // Tile di partenza: serve per spostare l'elementDraw tra un tile e l'altro.
    let previousTileI = startI;
    let previousTileJ = startJ;
    // Posizione corrente locale: persistita sul DB una sola volta alla fine
    // (come localCurrentTileI/J + updateEntityPositionOnApi di entity).
    let localCurrentTileI = startI;
    let localCurrentTileJ = startJ;

    const totalSteps = path.length;
    const moveInterval = MOVE_INTERVAL_MS; // 400ms per tile

    console.log(`[Brain] Starting movement along ${totalSteps} tiles`);

    // Prepara tutti gli step del movimento
    const movementSteps = path.map((step, index) => ({
        tile_i: step.i,
        tile_j: step.j,
        step: index + 1,
        delay_ms: (index + 1) * moveInterval,
    }));

    // Invia tutti i dati del movimento in un'unica chiamata Pusher
    const movePayload = {
        type: 'entity_movement',
        entity_uid: elementUid,
        steps: movementSteps,
        total_steps: totalSteps,
        interval_ms: moveInterval,
        path_length: totalSteps,
    };

    sendPusherEvent('entity_movement', movePayload, context)
        .then((ok) => {
            if (ok) console.log('[Brain] Movement data sent successfully via Pusher');
        });

    // Aggiorna la posizione locale dopo l'invio
    let currentStep = 0;
    const updatePosition = () => {
        if (currentStep >= totalSteps) {
            console.log('[Brain] Movement completed!');
            // Movimento terminato: persisti la posizione finale con UNA SOLA
            // chiamata API e cancella il path disegnato (come entity).
            updateElementPositionOnApi(localCurrentTileI, localCurrentTileJ, context);
            clearPathViaPusher(totalSteps, context);
            if (callback) callback();
            return;
        }

        const step = path[currentStep];
        localCurrentTileI = step.i;
        localCurrentTileJ = step.j;

        // Sposta l'elementDraw dal tile precedente a quello appena raggiunto
        moveElementDrawBetweenTiles(previousTileI, previousTileJ, step.i, step.j, tileCoordinates, context);
        previousTileI = step.i;
        previousTileJ = step.j;

        currentStep++;

        setTimeout(updatePosition, moveInterval);
    };

    // Inizia l'aggiornamento della posizione locale
    setTimeout(updatePosition, moveInterval);
}

/**
 * Port di drawPathViaPusher di entity: disegna il path come linea rossa
 * (multi_line) con punti al centro dei tile. I centri arrivano da
 * tile_coordinates del map container; fallback griglia teorica.
 */
function drawElementPathViaPusher(path, currentI, currentJ, targetI, targetJ, tileCoordinates, context) {
    if (!path || path.length === 0) {
        console.log('[Brain] No path to draw');
        return;
    }

    const requestId = 'path_' + Date.now();
    lastPathRequestId = requestId; // Salva il requestId per poterlo cancellare dopo
    const pathColor = '0xEF4444'; // Rosso per il path

    // Il path fa parte dello scroll group della mappa: così resta allineato ai tile
    const pathAttributes = { scroll_group: MAP_SCROLL_GROUP, z_index: PATH_Z_INDEX };

    // Centri (pixel) di tutti i tile del path, incluso quello di partenza
    const centers = [getTileCenter(currentI, currentJ, tileCoordinates)];
    path.forEach((step) => {
        centers.push(getTileCenter(step.i, step.j, tileCoordinates));
    });

    const pathItems = [];

    // Disegna le linee che collegano i punti: un unico multi_line con tutti i centri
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

    // Disegna i punti (cerchi) al centro di ogni tile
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

    console.log(`[Brain] Drawing path with ${centers.length} points`);
    sendDrawInterface(pathItems, requestId, context);
}

/**
 * Port di clearPathViaPusher di entity: cancella la linea e i punti del path
 * disegnato (update renderable=false con lo stesso requestId del draw).
 */
function clearPathViaPusher(pathLength, context) {
    if (!lastPathRequestId) {
        console.log('[Brain] No path to clear');
        return;
    }

    const requestId = lastPathRequestId;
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

    sendDrawInterface(clearItems, requestId, context);
}

/**
 * Port di updateEntityPositionOnApi di entity: persiste sul DB la posizione
 * finale dell'elemento (POST brain_flow/update_position), una sola volta a
 * fine movimento. Fire-and-forget con log.
 */
function updateElementPositionOnApi(tileI, tileJ, context) {
    if (tileI === lastPersistedTileI && tileJ === lastPersistedTileJ) {
        return Promise.resolve(true);
    }
    if (!context.elementHasPositionId) {
        console.error('[Brain] update_position: elementHasPositionId mancante nel context');
        return Promise.resolve(false);
    }
    return postJson('/api/auth/game/brain_flow/update_position', {
        element_has_position_id: context.elementHasPositionId,
        tile_i: tileI,
        tile_j: tileJ,
    }, context).then((result) => {
        if (result && result.success) {
            lastPersistedTileI = tileI;
            lastPersistedTileJ = tileJ;
            console.log(`[Brain] Posizione persistita: (${tileI}, ${tileJ})`);
            return true;
        }
        console.error('[Brain] update_position FAILED:', JSON.stringify(result));
        return false;
    }).catch((err) => {
        console.error('[Brain] update_position FAILED:', err.message);
        return false;
    });
}

/**
 * Port di moveEntityDrawBetweenTiles: invia al frontend lo spostamento
 * dell'elementDraw dal tile (fromI,fromJ) al tile (toI,toJ).
 */
function moveElementDrawBetweenTiles(fromI, fromJ, toI, toJ, tileCoordinates, context) {
    const requestId = 'element_move_' + Date.now() + '_' + Math.floor(Math.random() * 100000);
    const items = buildMoveItems(context.elementHasPositionUid, { i: fromI, j: fromJ }, { i: toI, j: toJ }, tileCoordinates);
    sendDrawInterface(items, requestId, context)
        .then((ok) => {
            if (ok) console.log(`[Brain] ElementDraw moved to tile (${toI}, ${toJ})`);
        });
}

/**
 * Coordinate pixel dei tile dal map container (command get_tile_coordinates,
 * come getTileCoordinatesFromMap di entity).
 */
function getTileCoordinatesFromMap() {
    return requestMapData({
        requestIdPrefix: 'coordinates',
        command: 'get_tile_coordinates',
        responseKey: 'tile_coordinates',
    });
}

/**
 * Centro (pixel) del tile (i, j) letto dalla matrice tile_coordinates del map
 * container (port di getTileCenter di entity: fallback griglia teorica).
 */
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

/**
 * Port di buildResetTilesOverColorCode di entity: ripristina il colore
 * originale dei tile di origine e arrivo dopo un movimento (toglie
 * l'over-color lasciato da un hover precedente).
 */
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

/**
 * Port di buildMoveEntityDrawCode di entity: sposta di (deltaX, deltaY) tutti
 * gli oggetti collegati al draw dell'elemento (attributes.uids), esclusa
 * l'immagine root che viene posizionata dall'item update assoluto.
 */
function buildMoveElementDrawCode(elementUid, fromI, fromJ, toI, toJ, tileCoordinates) {
    const fromCenter = getTileCenter(fromI, fromJ, tileCoordinates);
    const toCenter = getTileCenter(toI, toJ, tileCoordinates);
    const deltaX = toCenter.x - fromCenter.x;
    const deltaY = toCenter.y - fromCenter.y;

    return [
        '(function () {',
        `  var rootUid = ${JSON.stringify(elementUid)};`,
        `  var deltaX = ${deltaX};`,
        `  var deltaY = ${deltaY};`,
        '  var rootObject = (typeof objects !== "undefined") ? objects[rootUid] : null;',
        '  if (!rootObject) { console.warn("[ElementDraw] immagine element non trovata:", rootUid); return; }',
        '  var uids = (rootObject.attributes && Array.isArray(rootObject.attributes.uids)) ? rootObject.attributes.uids : [];',
        '  uids.forEach(function (uid) {',
        '    if (uid === rootUid) return; // immagine aggiornata dall\'item update (x/y assoluti)',
        '    var elementObject = objects[uid];',
        '    if (!elementObject) return;',
        '    if (typeof elementObject.x === "number") elementObject.x += deltaX;',
        '    if (typeof elementObject.y === "number") elementObject.y += deltaY;',
        '    if (Array.isArray(elementObject.points)) {',
        '      elementObject.points = elementObject.points.map(function (point) { return { x: point.x + deltaX, y: point.y + deltaY }; });',
        '    }',
        '    if (typeof redrawShapeFromObject === "function") redrawShapeFromObject(uid);',
        '  });',
        '})();',
    ].join('\n');
}

/**
 * Array walkable [i][j] dal map container (stesso request/response di entity).
 * @returns {Promise<{success:boolean, tile_walkable?:Array}>}
 */
function getWalkableFromMap() {
    return requestMapData({
        requestIdPrefix: 'walkable',
        command: 'get_tile_walkable',
        responseKey: 'tile_walkable',
    });
}

/**
 * Sessione unica verso il map container (port di openMapWebSocket +
 * queryTileInfo del runner): legge il welcome frame, poi invia le query
 * {command, params} una alla volta e raccoglie le risposte nello stesso
 * ordine. Ogni risposta ha timeout proprio; in caso di errore/close si
 * riprova col trasporto diretto.
 * @param {Array<{command:string, params:object}>} queries
 * @returns {Promise<Array<object|null>>} risposte allineate a queries (null se irraggiungibile)
 */
function requestMapCommands(queries) {
    if (!Array.isArray(queries) || queries.length === 0) {
        return Promise.resolve([]);
    }
    const transports = [
        () => `ws://${wsGatewayHost}:${wsGatewayPort}?port=${mapWsPort}`,
        () => `ws://${mapDirectHost}:${mapDirectPort}`,
    ];

    return new Promise((resolve) => {
        const results = new Array(queries.length).fill(null);
        const tryTransport = (transportIndex) => {
            if (transportIndex >= transports.length) {
                resolve(results);
                return;
            }
            const ws = new WebSocket(transports[transportIndex]());
            let index = -1; // -1: in attesa del welcome frame
            let done = false;
            let timeout = null;
            const arm = () => {
                clearTimeout(timeout);
                timeout = setTimeout(() => finish(false), WALKABLE_RESPONSE_TIMEOUT_MS);
            };
            const finish = (ok) => {
                if (done) return;
                done = true;
                clearTimeout(timeout);
                try { ws.close(); } catch (e) { /* già chiuso */ }
                if (ok) {
                    resolve(results);
                } else {
                    tryTransport(transportIndex + 1);
                }
            };
            const sendNext = () => {
                index++;
                if (index >= queries.length) {
                    finish(true);
                    return;
                }
                arm();
                try {
                    ws.send(JSON.stringify({ command: queries[index].command, params: queries[index].params }));
                } catch (e) {
                    finish(false);
                }
            };
            ws.on('open', arm);
            ws.on('message', (data) => {
                if (index < 0) {
                    // Welcome frame del map container: il runner lo legge e lo
                    // scarta prima di inviare i comandi.
                    sendNext();
                    return;
                }
                let response;
                try { response = JSON.parse(data.toString()); } catch (e) { return; }
                results[index] = response;
                sendNext();
            });
            ws.on('error', () => finish(false));
            ws.on('close', () => finish(false));
        };
        tryTransport(0);
    });
}

/**
 * Richiesta dati al map container via WebSocket: prova ws-gateway poi
 * connessione diretta, max 3 tentativi per trasporto (port di requestMapData).
 */
function requestMapData(config) {
    const { requestIdPrefix, command, responseKey } = config;
    const requestId = requestIdPrefix + '_' + Date.now() + '_' + Math.floor(Math.random() * 100000);
    const maxAttempts = 3;

    const transports = [
        { label: 'ws-gateway', buildUrl: () => `ws://${wsGatewayHost}:${wsGatewayPort}?port=${mapWsPort}` },
        { label: 'direct', buildUrl: () => `ws://${mapDirectHost}:${mapDirectPort}` },
    ];

    return new Promise((resolve) => {
        let isSettled = false;
        const finish = (payload) => {
            if (isSettled) return;
            isSettled = true;
            resolve(payload);
        };
        const failAll = () => {
            console.error(`[Brain] Map never provided ${responseKey} (requestId ${requestId})`);
            finish({ success: false, error: `${responseKey} not available from map` });
        };
        const nextAttempt = (transportIndex, attemptIndex) => {
            if (isSettled) return;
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
            if (isSettled) return;
            const transport = transports[transportIndex];
            const mapWsUrl = transport.buildUrl();
            const ws = new WebSocket(mapWsUrl);
            let isAttemptSettled = false;
            const settleAttempt = (handler) => {
                if (isAttemptSettled) return false;
                isAttemptSettled = true;
                clearTimeout(timeout);
                try { ws.close(); } catch (e) { /* già chiuso */ }
                handler();
                return true;
            };
            const timeout = setTimeout(() => {
                settleAttempt(() => nextAttempt(transportIndex, attemptIndex));
            }, WALKABLE_RESPONSE_TIMEOUT_MS);
            ws.on('open', () => {
                ws.send(JSON.stringify({ request_id: requestId, command }));
            });
            ws.on('message', (data) => {
                let response;
                try { response = JSON.parse(data.toString()); } catch (e) { return; }
                if (String(response.request_id || '') !== String(requestId)) return;
                settleAttempt(() => {
                    if (response.success && Array.isArray(response[responseKey])) {
                        const data = response[responseKey];
                        const offset = response.offset || { i: 0, j: 0 };
                        // L'offset viaggia come proprieta' dell'array: findPathBFS
                        // e getTileCenter lo usano per convertire le coordinate
                        // grezze (i,j) negli indici della matrice (extended incluse).
                        data.offset = offset;
                        finish({ success: true, [responseKey]: data, offset });
                        return;
                    }
                    nextAttempt(transportIndex, attemptIndex);
                });
            });
            ws.on('error', () => settleAttempt(() => nextAttempt(transportIndex, attemptIndex)));
            ws.on('close', () => settleAttempt(() => nextAttempt(transportIndex, attemptIndex)));
        };
        attemptTransport(0, 0);
    });
}

/**
 * BFS per il path più breve su griglia walkable (port di findPathBFS entity).
 * @returns {{success:boolean, path?:Array<{action:string,i:number,j:number}>, error?:string}}
 */
function findPathBFS(tileWalkable, startI, startJ, targetI, targetJ) {
    const rows = tileWalkable.length;
    const cols = tileWalkable[0] ? tileWalkable[0].length : 0;
    const off = tileWalkable.offset || { i: 0, j: 0 };

    // Conversione coordinate grezze -> indici di matrice (offset extended)
    const toIdx = (i, j) => ({ i: i - off.i, j: j - off.j });
    const inBounds = (mi, mj) => mi >= 0 && mi < rows && mj >= 0 && mj < cols;

    const s = toIdx(startI, startJ);
    const t = toIdx(targetI, targetJ);

    if (!inBounds(s.i, s.j) || !inBounds(t.i, t.j)) {
        return { success: false, error: 'Coordinates out of bounds' };
    }
    if (!tileWalkable[s.i][s.j] || !tileWalkable[t.i][t.j]) {
        return { success: false, error: 'Start or target position is not walkable' };
    }
    if (startI === targetI && startJ === targetJ) {
        return { success: true, path: [] };
    }

    const directions = [
        { di: -1, dj: 0, name: 'up' },
        { di: 1, dj: 0, name: 'down' },
        { di: 0, dj: 1, name: 'right' },
        { di: 0, dj: -1, name: 'left' },
    ];

    const visited = Array.from({ length: rows }, () => Array(cols).fill(false));
    const queue = [{ i: startI, j: startJ, path: [] }];
    visited[s.i][s.j] = true;

    while (queue.length > 0) {
        const current = queue.shift();
        for (const dir of directions) {
            const newI = current.i + dir.di;
            const newJ = current.j + dir.dj;
            const n = toIdx(newI, newJ);
            if (inBounds(n.i, n.j) &&
                tileWalkable[n.i][n.j] && !visited[n.i][n.j]) {
                const newPath = [...current.path, { action: dir.name, i: newI, j: newJ }];
                if (newI === targetI && newJ === targetJ) {
                    return { success: true, path: newPath };
                }
                visited[n.i][n.j] = true;
                queue.push({ i: newI, j: newJ, path: newPath });
            }
        }
    }

    return { success: false, error: 'No path found to target' };
}

/**
 * Update del border del neurone via pusher evento 'update_draw'
 * (uid risolto con l'API border-uid esposta dal container).
 */
async function updateNeuronBorder(neuronId, borderColor, context) {
    if (typeof context.fetchNeuronBorderUid !== 'function') {
        return;
    }
    const borderUid = await context.fetchNeuronBorderUid(neuronId);
    if (!borderUid) {
        return;
    }
    await sendUpdateDraw(borderUid, { borderColor }, null, context);
}

/**
 * Items 'draw_interface' per lo spostamento dell'elemento (port di
 * buildEntityDrawMoveItems di entity): update posizione (origin top-left,
 * come ElementDraw), interactive_events dei tile di partenza/arrivo, reset
 * over-color e spostamento degli oggetti collegati al draw (uids).
 */
function buildMoveItems(elementUid, from, target, tileCoordinates) {
    const items = [{
        type: 'update',
        uid: elementUid,
        attributes: {
            x: TILE_SIZE * target.j + MAP_START_X,
            y: TILE_SIZE * target.i + MAP_START_Y,
            z_index: ELEMENT_Z_INDEX,
        },
    }];

    const toTileUid = 'square_' + target.i + '_' + target.j;

    if (from) {
        const fromTileUid = 'square_' + from.i + '_' + from.j;
        // Tile di partenza: l'elemento lo ha lasciato -> riaggancia over
        items.push({
            type: 'update',
            uid: fromTileUid,
            attributes: { interactive_events: { add: ['pointerover', 'pointerout'] } },
        });
        items.push({
            type: 'code',
            code: buildResetTilesOverColorCode(fromTileUid, toTileUid),
        });
        items.push({
            type: 'code',
            code: buildMoveElementDrawCode(elementUid, from.i, from.j, target.i, target.j, tileCoordinates),
        });
    }

    // Tile di arrivo: ora occupato -> rimuove gli eventi over
    items.push({
        type: 'update',
        uid: toTileUid,
        attributes: { interactive_events: { remove: ['pointerover', 'pointerout'] } },
    });

    return items;
}

function resolvePlayerId(context) {
    return context.playerId || Number(process.env.ELEMENT_PLAYER_ID || process.env.PLAYER_ID || 0);
}

function sendPusherEvent(event, payload, context) {
    const playerId = resolvePlayerId(context);
    if (!playerId) {
        return Promise.resolve(false);
    }
    return pusher.trigger('player_' + playerId + '_channel', event, payload)
        .then(() => true)
        .catch((error) => {
            console.error(`[Brain] ${event} FAILED: ${error.message}`);
            return false;
        });
}

function sendUpdateDraw(borderUid, attributes, object, context) {
    const playerId = resolvePlayerId(context);
    if (!playerId || !borderUid) {
        return Promise.resolve(false);
    }
    return pusher.trigger('player_' + playerId + '_channel', 'update_draw', {
        player_id: playerId,
        border_uid: borderUid,
        attributes,
        object: object || null,
    }).then(() => true).catch((error) => {
        console.error(`[Brain] update_draw FAILED (${borderUid}): ${error.message}`);
        return false;
    });
}

function sendDrawInterface(items, requestId, context) {
    const playerId = resolvePlayerId(context);
    if (!playerId) {
        return Promise.resolve(false);
    }
    return pusher.trigger('player_' + playerId + '_channel', 'draw_interface', {
        type: 'draw_interface',
        request_id: requestId,
        player_id: playerId,
        items,
    }).then(() => true).catch((error) => {
        console.error(`[Brain] draw_interface FAILED (${requestId}): ${error.message}`);
        return false;
    });
}

/**
 * Scarica i percorsi possibili dello BrainSchedule dall'API brain_flow/paths.
 * @returns {Promise<object|null>} il JSON della risposta, null se non disponibile
 */
function fetchBrainPaths(brainScheduleId, context) {
    return postJson('/api/auth/game/brain_flow/paths', { brain_schedule_id: brainScheduleId }, context);
}

/**
 * Chiama l'API che porta lo BrainSchedule allo stato finale.
 */
function finishBrainSchedule(brainScheduleId, context) {
    return postJson('/api/auth/game/brain_flow/finish', { brain_schedule_id: brainScheduleId }, context);
}

/**
 * POST JSON verso il backend con session cookie + XSRF.
 * @returns {Promise<object|null>} risposta decodificata, null su errore/sessione assente
 */
function postJson(path, payload, context) {
    const backendUrl = context.backendUrl;
    const sessionCookie = context.getSessionCookie ? context.getSessionCookie() : null;
    const xsrfToken = context.getXsrfToken ? context.getXsrfToken() : null;

    if (!backendUrl || !sessionCookie) {
        console.warn(`[Brain] ${path} skipped — no backend session available`);
        return Promise.resolve(null);
    }

    const url = new URL(backendUrl);
    const postData = JSON.stringify(payload);

    const options = {
        hostname: url.hostname,
        port: url.port || 80,
        path,
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Content-Length': Buffer.byteLength(postData),
            Accept: 'application/json',
            Cookie: sessionCookie,
            'X-XSRF-TOKEN': xsrfToken,
        },
    };

    return new Promise((resolve) => {
        const req = http.request(options, (res) => {
            let data = '';
            res.on('data', (chunk) => { data += chunk; });
            res.on('end', () => {
                try {
                    resolve(data ? JSON.parse(data) : {});
                } catch (error) {
                    console.error(`[Brain] ${path} parse error: ${error.message}`);
                    resolve(null);
                }
            });
        });

        req.on('error', (error) => {
            console.error(`[Brain] ${path} request error: ${error.message}`);
            resolve(null);
        });

        req.write(postData);
        req.end();
    });
}

module.exports = { executeBrain };
