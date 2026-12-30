<?php

namespace App\Services;

use App\Helper\Helper;
use App\Models\MapDetail;
use App\Models\Container;
use App\Models\Entity;
use App\Models\ElementHasPosition;
use App\Models\Image;
use App\Models\Neuron;
use App\Models\NeuronLink;
use App\Models\Player;
use RuntimeException;
use InvalidArgumentException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use WebSocket\Client;

class DockerContainerService
{
    private string $websocketGatewayContainer;
    private string $websocketGatewayImage;
    private int $websocketGatewayPort;

    public function __construct()
    {
        $this->websocketGatewayContainer = (string) config('remote_docker.websocket_gateway_container');
        $this->websocketGatewayImage = (string) config('remote_docker.websocket_gateway_image');
        $this->websocketGatewayPort = (int) config('remote_docker.websocket_gateway_port', 9001);
    }

    public function createContainersForPlayer(Player $player): void
    {
        $this->ensurePlayerVolume($player);

        // Pre-verifica tutte le immagini necessarie in una sola chiamata SSH
        $this->ensureImagesExist([
            'entity:latest',
            'map:latest',
            'player:latest',
            'objective:latest',
            'cache-sync:latest',
            'chimical-element:latest',
            'score:latest',
            'alert:latest',
            'evolution:latest',
        ]);

        $entities = Entity::query()
            ->whereHas('specie', function ($query) use ($player) {
                $query->where('player_id', $player->id);
            })
            ->get();

        if ($entities->isEmpty()) {
            throw new RuntimeException("Nessuna entity trovata per il player {$player->id}");
        }

        $mapDetail = MapDetail::query()->find($player->map_detail_id);
        if (!$mapDetail) {
            throw new RuntimeException("Nessun mapDetail trovato per il player {$player->id}");
        }

        // Crea PRIMA il map container: le entity hanno bisogno della sua ws_port reale
        $mapContainer = $this->createMapContainer($mapDetail, $player->id, false);
        $mapWsPort = $mapContainer && $mapContainer->ws_port ? (int) $mapContainer->ws_port : null;

        foreach ($entities as $entity) {
            /** @var Entity $entity */
            $this->createEntityContainer($entity, $player->id, false, $mapWsPort);
        }

        $this->createPlayerContainer($player, false);
        $this->createObjectiveContainer($player, false);
        $this->createCacheSyncContainer($player, false);
        $this->createChimicalElementContainer($mapDetail, $player->id, false);
        $this->createScoreContainer($player, false);
        $this->createAlertContainer($player, false);
        $this->createEvolutionContainer($player, false);
    }

    public function startContainersForPlayer(Player $player): void
    {
        $this->startContainer($player);
    }

    public function stopContainersForPlayer(Player $player): void
    {
        // Prefer a single CLI operation for all containers of this player
        $this->stopContainer($player);
    }

    public function stopElementHasPositionContainers(array $elementHasPositionIds): void
    {
        if (empty($elementHasPositionIds)) {
            return;
        }

        $containers = Container::query()
            ->where('parent_type', Container::PARENT_TYPE_ELEMENT_HAS_POSITION)
            ->whereIn('parent_id', array_map('strval', $elementHasPositionIds))
            ->get();

        foreach ($containers as $containerRecord) {
            try {
                $this->executeRemoteDockerCommand(['stop', $containerRecord->container_id]);
                \Log::info("Container {$containerRecord->container_id} terminato per ElementHasPosition {$containerRecord->parent_id}");
            } catch (\Throwable $e) {
                \Log::error("Errore nella terminazione del container {$containerRecord->container_id}: " . $e->getMessage());
            }
        }
    }

    /**
     * Deletes (docker rm -f) every container linked to the given ElementHasPosition
     * IDs and removes the corresponding DB records.
     */
    public function deleteElementHasPositionContainers(array $elementHasPositionIds): void
    {
        if (empty($elementHasPositionIds)) {
            return;
        }

        $containers = Container::query()
            ->where('parent_type', Container::PARENT_TYPE_ELEMENT_HAS_POSITION)
            ->whereIn('parent_id', array_map('strval', $elementHasPositionIds))
            ->get();

        foreach ($containers as $containerRecord) {
            try {
                $this->deleteContainer($containerRecord, true);
                // Remove the DB record after successful docker rm
                $containerRecord->delete();
                \Log::info("Container {$containerRecord->container_id} rimosso per ElementHasPosition {$containerRecord->parent_id}");
            } catch (\Throwable $e) {
                \Log::error("Errore nella rimozione del container {$containerRecord->container_id}: " . $e->getMessage());
            }
        }
    }

    public function createEntityContainer(Entity $entity, int $playerId, bool $start = false, ?int $mapWsPort = null): Container
    {
        $imageName = 'entity:latest';
        $this->ensureImageExists($imageName);

        // Su --network host i nomi contenitore NON risolvono: serve l'IP dell'host (127.0.0.1)
        $dockerHostIp = (string) (config('remote_docker.docker_host_ip') ?: '127.0.0.1');

        // Reverb (Pusher) deve essere raggiunto sul loopback della VM (127.0.0.1):
        // i tunnel invertiti di start.bat (ssh -R 8081:127.0.0.1:8081) ascoltano
        // solo su loopback, non sul gateway del bridge Docker. Stesso pattern di
        // createAlertContainer().
        $reverbHost = env('REVERB_HOST') ?: 'localhost';
        if ($reverbHost === 'localhost' || $reverbHost === '127.0.0.1') {
            $reverbHost = '127.0.0.1';
        }

        // Porta reale del map container (dinamica, non 8080): la cerca se non passata
        $mapWsPort = $mapWsPort ?: $this->resolveMapWsPort($playerId);

        $wsPort = $this->nextWsPort();
        $name = 'entity_' . $entity->uid;
        $env = [
            'ENTITY_UID=' . $entity->uid,
            'ENTITY_TILE_I=' . $entity->tile_i,
            'ENTITY_TILE_J=' . $entity->tile_j,
            'ENTITY_PLAYER_ID=' . $playerId,
            'BACKEND_URL=' . $this->backendUrl(),
            'API_USER_EMAIL=' . (env('API_USER_EMAIL') ?: 'api@email.it'),
            'API_USER_PASSWORD=' . (env('API_USER_PASSWORD') ?: 'api'),
            'WS_PORT=' . $wsPort,
            'REVERB_HOST=' . $reverbHost,
            'REVERB_PORT=' . (env('REVERB_PORT') ?: '8081'),
            'REVERB_SCHEME=' . (env('REVERB_SCHEME') ?: 'http'),
            'REVERB_APP_ID=' . (env('REVERB_APP_ID') ?: 'game'),
            'REVERB_APP_KEY=' . (env('REVERB_APP_KEY') ?: 'game-key'),
            'REVERB_APP_SECRET=' . (env('REVERB_APP_SECRET') ?: 'game-secret'),
            'DOCKER_HOST_IP=' . $dockerHostIp,
            'WS_GATEWAY_HOST=' . $dockerHostIp,
            'WS_GATEWAY_PORT=' . (env('WS_GATEWAY_PORT') ?: '9001'),
            'MAP_WS_PORT=' . ($mapWsPort ?: (env('MAP_WS_PORT') ?: '8080')),
            'MAP_DIRECT_HOST=' . $dockerHostIp,
            'MAP_DIRECT_PORT=' . ($mapWsPort ?: (env('MAP_WS_PORT') ?: '8080')),
            // Geometria della mappa e scroll group (stesse costanti usate dal
            // disegno della mappa): servono al container entity per posizionare
            // path ed entity quando le coordinate dei tile non sono disponibili
            'TILE_SIZE=' . Helper::TILE_SIZE,
            'MAP_START_X=' . Helper::MAP_START_X,
            'MAP_START_Y=' . Helper::MAP_START_Y,
            'MAP_SCROLL_GROUP=' . Helper::MAP_SCROLL_GROUP_MAIN,
        ];

        $labels = $this->playerGroupingLabels($playerId, 'entity');

        $containerId = $this->createAndMaybeStartCLI(
            $name,
            $imageName,
            $env,
            $labels,
            $wsPort,
            $start,
            $this->playerVolumeMountByPlayerId($playerId)
        );

        return Container::query()->create([
            'container_id' => $containerId,
            'name' => $name,
            'parent_type' => Container::PARENT_TYPE_ENTITY,
            'parent_id' => $entity->id,
            'ws_port' => $wsPort,
            'image_id' => $this->getImageIdFromDockerName($imageName),
        ]);
    }

    public function createMapContainer(MapDetail $mapDetail, int $playerId, bool $start = false): Container
    {
        $imageName = 'map:latest';
        $this->ensureImageExists($imageName);

        $wsPort = $this->nextWsPort();
        $name = 'map_' . $mapDetail->id;
        // Reverb (Pusher) su loopback della VM, stesso pattern degli altri container
        $reverbHost = env('REVERB_HOST') ?: 'localhost';
        if ($reverbHost === 'localhost' || $reverbHost === '127.0.0.1') {
            $reverbHost = '127.0.0.1';
        }
        $env = [
            'BACKEND_URL=' . $this->backendUrl(),
            'API_USER_EMAIL=' . (env('API_USER_EMAIL') ?: 'api@email.it'),
            'API_USER_PASSWORD=' . (env('API_USER_PASSWORD') ?: 'api'),
            'MAP_DETAIL_ID=' . $mapDetail->id,
            'PLAYER_ID=' . $playerId,
            'WS_PORT=' . $wsPort,
            'REVERB_HOST=' . $reverbHost,
            'REVERB_PORT=' . (env('REVERB_PORT') ?: '8081'),
            'REVERB_SCHEME=' . (env('REVERB_SCHEME') ?: 'http'),
            'REVERB_APP_ID=' . (env('REVERB_APP_ID') ?: 'game'),
            'REVERB_APP_KEY=' . (env('REVERB_APP_KEY') ?: 'game-key'),
            'REVERB_APP_SECRET=' . (env('REVERB_APP_SECRET') ?: 'game-secret'),
        ];

        $labels = $this->playerGroupingLabels($playerId, 'map');

        $containerId = $this->createAndMaybeStartCLI(
            $name,
            $imageName,
            $env,
            $labels,
            $wsPort,
            $start,
            $this->playerVolumeMountByPlayerId($playerId)
        );

        return Container::query()->create([
            'container_id' => $containerId,
            'name' => $name,
            'parent_type' => Container::PARENT_TYPE_MAP,
            'parent_id' => $mapDetail->id,
            'ws_port' => $wsPort,
            'image_id' => $this->getImageIdFromDockerName($imageName),
        ]);
    }

    public function createPlayerContainer(Player $player, bool $start = false): Container
    {
        $imageName = 'player:latest';
        $this->ensureImageExists($imageName);
        $this->ensurePlayerVolume($player);

        $wsPort = $this->nextWsPort();
        $name = 'player_' . $player->id;
        $env = [
            'BACKEND_URL=' . $this->backendUrl(),
            'API_USER_EMAIL=' . (env('API_USER_EMAIL') ?: 'api@email.it'),
            'API_USER_PASSWORD=' . (env('API_USER_PASSWORD') ?: 'api'),
            'PLAYER_ID=' . $player->id,
            'WS_PORT=' . $wsPort,
        ];
        $labels = $this->playerGroupingLabels($player->id, 'player');

        $containerId = $this->createAndMaybeStartCLI(
            $name,
            $imageName,
            $env,
            $labels,
            $wsPort,
            $start,
            $this->playerVolumeMount($player)
        );

        return Container::query()->create([
            'container_id' => $containerId,
            'name' => $name,
            'parent_type' => Container::PARENT_TYPE_PLAYER,
            'parent_id' => $player->id,
            'ws_port' => $wsPort,
            'image_id' => $this->getImageIdFromDockerName($imageName),
        ]);
    }

    public function createObjectiveContainer(Player $player, bool $start = false): Container
    {
        $imageName = 'objective:latest';
        $this->ensureImageExists($imageName);

        $name = 'objective_' . $player->id;
        $env = [
            'BACKEND_URL=' . $this->backendUrl(),
            'API_USER_EMAIL=' . (env('API_USER_EMAIL') ?: 'api@email.it'),
            'API_USER_PASSWORD=' . (env('API_USER_PASSWORD') ?: 'api'),
            'PLAYER_ID=' . $player->id,
        ];
        $labels = $this->playerGroupingLabels($player->id, 'objective');

        $containerId = $this->createAndMaybeStartCLI(
            $name,
            $imageName,
            $env,
            $labels,
            null,
            $start,
            $this->playerVolumeMount($player)
        );

        return Container::query()->create([
            'container_id' => $containerId,
            'name' => $name,
            'parent_type' => Container::PARENT_TYPE_OBJECTIVE,
            'parent_id' => $player->id,
            'ws_port' => null,
            'image_id' => $this->getImageIdFromDockerName($imageName),
        ]);
    }

    public function createCacheSyncContainer(Player $player, bool $start = false): Container
    {
        $imageName = 'cache-sync:latest';
        $this->ensureImageExists($imageName);
        $this->ensurePlayerVolume($player);

        $name = 'cache_sync_' . $player->id;
        $env = [
            'BACKEND_URL=' . $this->backendUrl(),
            'API_USER_EMAIL=' . (env('API_USER_EMAIL') ?: 'api@email.it'),
            'API_USER_PASSWORD=' . (env('API_USER_PASSWORD') ?: 'api'),
            'PLAYER_ID=' . $player->id,
        ];
        $labels = $this->playerGroupingLabels($player->id, 'cache-sync');

        $containerId = $this->createAndMaybeStartCLI(
            $name,
            $imageName,
            $env,
            $labels,
            null,
            $start,
            $this->playerVolumeMount($player)
        );

        return Container::query()->create([
            'container_id' => $containerId,
            'name' => $name,
            'parent_type' => Container::PARENT_TYPE_CACHE_SYNC,
            'parent_id' => $player->id,
            'ws_port' => null,
            'image_id' => $this->getImageIdFromDockerName($imageName),
        ]);
    }

    public function createChimicalElementContainer(MapDetail $mapDetail, int $playerId, bool $start = false): Container
    {
        $imageName = 'chimical-element:latest';
        $this->ensureImageExists($imageName);

        $name = 'chimical_element_' . $mapDetail->id;
        $env = [
            'BACKEND_URL=' . $this->backendUrl(),
            'API_USER_EMAIL=' . (env('API_USER_EMAIL') ?: 'api@email.it'),
            'API_USER_PASSWORD=' . (env('API_USER_PASSWORD') ?: 'api'),
            'MAP_DETAIL_ID=' . $mapDetail->id,
        ];
        $labels = $this->playerGroupingLabels($playerId, 'chimical-element');

        $containerId = $this->createAndMaybeStartCLI(
            $name,
            $imageName,
            $env,
            $labels,
            null,
            $start,
            $this->playerVolumeMountByPlayerId($playerId)
        );

        return Container::query()->create([
            'container_id' => $containerId,
            'name' => $name,
            'parent_type' => Container::PARENT_TYPE_CHIMICAL_ELEMENT,
            'parent_id' => $mapDetail->id,
            'ws_port' => null,
            'image_id' => $this->getImageIdFromDockerName($imageName),
        ]);
    }

    public function createScoreContainer(Player $player, bool $start = false): Container
    {
        $imageName = 'score:latest';
        $this->ensureImageExists($imageName);

        $wsPort = $this->nextWsPort();
        $name = 'score_' . $player->id;
        $env = [
            'BACKEND_URL=' . $this->backendUrl(),
            'API_USER_EMAIL=' . (env('API_USER_EMAIL') ?: 'api@email.it'),
            'API_USER_PASSWORD=' . (env('API_USER_PASSWORD') ?: 'api'),
            'PLAYER_ID=' . $player->id,
            'WS_PORT=' . $wsPort,
        ];
        $labels = $this->playerGroupingLabels($player->id, 'score');

        $containerId = $this->createAndMaybeStartCLI(
            $name,
            $imageName,
            $env,
            $labels,
            $wsPort,
            $start,
            $this->playerVolumeMount($player)
        );

        return Container::query()->create([
            'container_id' => $containerId,
            'name' => $name,
            'parent_type' => Container::PARENT_TYPE_SCORE,
            'parent_id' => $player->id,
            'ws_port' => $wsPort,
            'image_id' => $this->getImageIdFromDockerName($imageName),
        ]);
    }

    public function createAlertContainer(Player $player, bool $start = false): Container
    {
        $imageName = 'alert:latest';
        $this->ensureImageExists($imageName);

        $wsPort = $this->nextWsPort();
        $name = 'alert_' . $player->id;
        $reverbHost = env('REVERB_HOST') ?: 'localhost';
        if ($reverbHost === 'localhost' || $reverbHost === '127.0.0.1') {
            // Con --network host e tunnel SSH, 127.0.0.1 del container è l'host remoto
            $reverbHost = '127.0.0.1';
        }
        $env = [
            'WS_PORT=' . $wsPort,
            'REVERB_APP_ID=' . (env('REVERB_APP_ID') ?: 'game'),
            'REVERB_APP_KEY=' . (env('REVERB_APP_KEY') ?: 'game-key'),
            'REVERB_APP_SECRET=' . (env('REVERB_APP_SECRET') ?: 'game-secret'),
            'REVERB_HOST=' . $reverbHost,
            'REVERB_PORT=' . (env('REVERB_PORT') ?: '8081'),
            'REVERB_SCHEME=' . (env('REVERB_SCHEME') ?: 'http'),
            'DOCKER_HOST_IP=' . (config('remote_docker.docker_host_ip') ?: ''),
        ];
        $labels = $this->playerGroupingLabels($player->id, 'alert');

        $containerId = $this->createAndMaybeStartCLI(
            $name,
            $imageName,
            $env,
            $labels,
            $wsPort,
            $start,
            $this->playerVolumeMount($player)
        );

        return Container::query()->create([
            'container_id' => $containerId,
            'name' => $name,
            'parent_type' => Container::PARENT_TYPE_ALERT,
            'parent_id' => $player->id,
            'ws_port' => $wsPort,
            'image_id' => $this->getImageIdFromDockerName($imageName),
        ]);
    }

    public function createEvolutionContainer(Player $player, bool $start = false): Container
    {
        $imageName = 'evolution:latest';
        $this->ensureImageExists($imageName);

        $wsPort = $this->nextWsPort();
        $name = 'evolution_' . $player->id;
        $env = [
            'BACKEND_URL=' . $this->backendUrl(),
            'API_USER_EMAIL=' . (env('API_USER_EMAIL') ?: 'api@email.it'),
            'API_USER_PASSWORD=' . (env('API_USER_PASSWORD') ?: 'api'),
            'PLAYER_ID=' . $player->id,
            'WS_PORT=' . $wsPort,
        ];
        $labels = $this->playerGroupingLabels($player->id, 'evolution');

        $containerId = $this->createAndMaybeStartCLI(
            $name,
            $imageName,
            $env,
            $labels,
            $wsPort,
            $start,
            $this->playerVolumeMount($player)
        );

        return Container::query()->create([
            'container_id' => $containerId,
            'name' => $name,
            'parent_type' => Container::PARENT_TYPE_EVOLUTION,
            'parent_id' => $player->id,
            'ws_port' => $wsPort,
            'image_id' => $this->getImageIdFromDockerName($imageName),
        ]);
    }

    public function createElementHasPositionContainer(ElementHasPosition $elementHasPosition, bool $start = false): Container
    {
        $imageName = 'element:latest';
        $this->ensureImageExists($imageName);

        // Stesso pattern di createEntityContainer: Reverb su loopback della VM.
        $dockerHostIp = (string) (config('remote_docker.docker_host_ip') ?: '127.0.0.1');
        $reverbHost = env('REVERB_HOST') ?: 'localhost';
        if ($reverbHost === 'localhost' || $reverbHost === '127.0.0.1') {
            $reverbHost = '127.0.0.1';
        }

        $wsPort = $this->nextWsPort();
        $name = 'element_' . $elementHasPosition->uid;
        $env = [
            'BACKEND_URL=' . $this->backendUrl(),
            'API_USER_EMAIL=' . (env('API_USER_EMAIL') ?: 'api@email.it'),
            'API_USER_PASSWORD=' . (env('API_USER_PASSWORD') ?: 'api'),
            'ELEMENT_HAS_POSITION_ID=' . $elementHasPosition->id,
            'ELEMENT_HAS_POSITION_UID=' . $elementHasPosition->uid,
            'PLAYER_ID=' . (int) $elementHasPosition->player_id,
            'WS_PORT=' . $wsPort,
            'REVERB_HOST=' . $reverbHost,
            'REVERB_PORT=' . (env('REVERB_PORT') ?: '8081'),
            'REVERB_SCHEME=' . (env('REVERB_SCHEME') ?: 'http'),
            'REVERB_APP_ID=' . (env('REVERB_APP_ID') ?: 'game'),
            'REVERB_APP_KEY=' . (env('REVERB_APP_KEY') ?: 'game-key'),
            'REVERB_APP_SECRET=' . (env('REVERB_APP_SECRET') ?: 'game-secret'),
            'DOCKER_HOST_IP=' . $dockerHostIp,
            'WS_GATEWAY_HOST=' . $dockerHostIp,
            'WS_GATEWAY_PORT=' . (env('WS_GATEWAY_PORT') ?: '9001'),
            'MAP_WS_PORT=' . ($this->resolveMapWsPort((int) $elementHasPosition->player_id) ?: (env('MAP_WS_PORT') ?: '8080')),
            'MAP_DIRECT_HOST=' . $dockerHostIp,
            'MAP_DIRECT_PORT=' . ($this->resolveMapWsPort((int) $elementHasPosition->player_id) ?: (env('MAP_WS_PORT') ?: '8080')),
            'TILE_SIZE=' . Helper::TILE_SIZE,
            'MAP_START_X=' . Helper::MAP_START_X,
            'MAP_START_Y=' . Helper::MAP_START_Y,
            'MAP_SCROLL_GROUP=' . Helper::MAP_SCROLL_GROUP_MAIN,
            // Tipi neurone (App\Models\Neuron) usati da brain.js
            'NEURON_TYPE_DETECTION=' . Neuron::TYPE_DETECTION,
            'NEURON_TYPE_PATH=' . Neuron::TYPE_PATH,
            'NEURON_TYPE_ATTACK=' . Neuron::TYPE_ATTACK,
            'NEURON_TYPE_MOVEMENT=' . Neuron::TYPE_MOVEMENT,
            'NEURON_TYPE_START=' . Neuron::TYPE_START,
            'NEURON_TYPE_END=' . Neuron::TYPE_END,
            'NEURON_TYPE_READ_CHIMICAL_ELEMENT=' . Neuron::TYPE_READ_CHIMICAL_ELEMENT,
            'NEURON_TYPE_READ_GENE=' . Neuron::TYPE_READ_GENE,
            'NEURON_TYPE_MAX_VALUE_GENE=' . Neuron::TYPE_MAX_VALUE_GENE,
            'NEURON_TYPE_CONSUME=' . Neuron::TYPE_CONSUME,
            // Condition dei link (App\Models\NeuronLink) usate da brain.js
            'NEURON_CONDITION_TRIGGER=' . NeuronLink::PORT_TRIGGER,
            'NEURON_CONDITION_DETECTION_SUCCESS=' . NeuronLink::PORT_DETECTION_SUCCESS,
            'NEURON_CONDITION_DETECTION_FAILURE=' . NeuronLink::PORT_DETECTION_FAILURE,
            'NEURON_CONDITION_DEFAULT_CHIMICAL_ELEMENT=' . NeuronLink::DEFAULT_CHIMICAL_ELEMENT,
        ];
        $labels = $this->playerGroupingLabels((int) $elementHasPosition->player_id, 'element');

        $containerId = $this->createAndMaybeStartCLI(
            $name,
            $imageName,
            $env,
            $labels,
            $wsPort,
            $start,
            $this->playerVolumeMountByPlayerId((int) $elementHasPosition->player_id)
        );

        return Container::query()->create([
            'container_id' => $containerId,
            'name' => $name,
            'parent_type' => Container::PARENT_TYPE_ELEMENT_HAS_POSITION,
            'parent_id' => $elementHasPosition->id,
            'ws_port' => $wsPort,
            'image_id' => $this->getImageIdFromDockerName($imageName),
        ]);
    }

    /**
     * Esegue comandi docker passando per il server remoto SSH.
     */
    private function executeRemoteDockerCommand(array $dockerArgs): string
    {
        $dockerCmd = 'docker ' . implode(' ', array_map('escapeshellarg', $dockerArgs));

        $process = new Process([
            'gcloud', 'compute', 'ssh',
            '--zone', config('remote_docker.gcloud_zone'),
            config('remote_docker.gcloud_instance'),
            '--project', config('remote_docker.gcloud_project'),
            '--tunnel-through-iap',
            '--command', $dockerCmd,
        ]);

        $process->setTimeout(300);
        $env = getenv();
        if (is_array($env)) {
            $env['CLOUDSDK_PYTHON'] = 'C:\\Python314\\python.exe';
            $process->setEnv($env);
        }
        $process->run();

        if (!$process->isSuccessful()) {
            throw new RuntimeException("Comando Docker remoto fallito ($dockerCmd): " . trim($process->getErrorOutput() ?: $process->getOutput()));
        }

        return trim($process->getOutput());
    }

    /** @var array<string, bool> */
    private array $verifiedImages = [];

    private function ensureImageExists(string $imageName): void
    {
        if (isset($this->verifiedImages[$imageName])) {
            return;
        }

        try {
            $output = $this->executeRemoteDockerCommand(['image', 'inspect', $imageName]);
            // If we get here, the image exists
            $this->verifiedImages[$imageName] = true;
        } catch (\Exception $e) {
            // Image truly doesn't exist
            throw new RuntimeException("Immagine '$imageName' non trovata. Esegui prima: php artisan docker:build. Detto errore: " . $e->getMessage());
        }
    }

    private function getImageIdFromDockerName(string $dockerImageName): ?int
    {
        $parts = explode(':', $dockerImageName);
        $imageName = $parts[0];
        $tag = $parts[1] ?? 'latest';

        $image = Image::where('docker_image_name', $imageName)
            ->where('docker_tag', $tag)
            ->where('is_active', true)
            ->first();

        return $image ? $image->id : null;
    }

    /**
     * Verifica più immagini con una sola chiamata SSH.
     *
     * @param string[] $imageNames
     */
    public function ensureImagesExist(array $imageNames): void
    {
        $toCheck = array_filter($imageNames, fn($n) => !isset($this->verifiedImages[$n]));
        if (empty($toCheck)) {
            return;
        }

        try {
            $this->executeRemoteDockerCommand(array_merge(['image', 'inspect'], array_values($toCheck)));
            foreach ($toCheck as $name) {
                $this->verifiedImages[$name] = true;
            }
        } catch (\Exception $e) {
            throw new RuntimeException("Una o più immagini non trovate: " . implode(', ', $toCheck) . ". Esegui prima: php artisan docker:build.");
        }
    }

    private function nextWsPort(): int
    {
        $maxPort = Container::query()->whereNotNull('ws_port')->max('ws_port') ?? 9000;
        return $maxPort + 1;
    }

    /**
     * Recupera la ws_port reale del container MAP per la map_detail del player.
     * Con --network host la porta del map è dinamica (9000+), non 8080.
     */
    private function resolveMapWsPort(int $playerId): ?int
    {
        $player = Player::query()->find($playerId);
        if (!$player || (int) $player->map_detail_id <= 0) {
            return null;
        }

        $mapContainer = Container::query()
            ->where('parent_type', Container::PARENT_TYPE_MAP)
            ->where('parent_id', $player->map_detail_id)
            ->whereNotNull('ws_port')
            ->orderByDesc('id')
            ->first();

        return $mapContainer ? (int) $mapContainer->ws_port : null;
    }

    public function ensureWebSocketGatewayRunning(): void
    {
        $containerName = $this->websocketGatewayContainer;
        $gatewayPort = $this->websocketGatewayPort;

        if ($containerName === '' || $gatewayPort <= 0) {
            throw new RuntimeException('Configurazione gateway websocket non valida.');
        }

        try {
            $status = strtolower(trim($this->executeRemoteDockerCommand([
                'inspect',
                '--format={{.State.Status}}',
                $containerName,
            ])));

            if ($status === 'running') {
                return;
            }

            if ($status !== '') {
                $this->executeRemoteDockerCommand(['start', $containerName]);
                return;
            }
        } catch (\Throwable $e) {
            // Container assente: proviamo a crearlo.
        }

        $this->ensureImageExists($this->websocketGatewayImage);

        $args = [
            'run',
            '-d',
            '--restart',
            'unless-stopped',
            '--name',
            $containerName,
            '--network',
            'host',
            '-e',
            'GATEWAY_PORT=' . $gatewayPort,
            '-e',
            'GATEWAY_TARGET_HOST=127.0.0.1',
            $this->websocketGatewayImage,
        ];

        $this->executeRemoteDockerCommand($args);
        \Log::info("WebSocket gateway remoto avviato", [
            'container' => $containerName,
            'port' => $gatewayPort,
        ]);
    }

    public function websocketGatewayUrlForPort(int $port): string
    {
        $host = (string) config('remote_docker.docker_host_ip');
        $gatewayPort = $this->websocketGatewayPort;
        if ($host === '' || $gatewayPort <= 0) {
            throw new RuntimeException('Configurazione gateway websocket non valida.');
        }

        return "ws://{$host}:{$gatewayPort}/?port=" . max(1, $port);
    }

    private function backendUrl(): string
    {
        $appUrl = config('app.url') ?: 'http://localhost';
        $backendPort = env('BACKEND_PORT', '8085');
        $parsedUrl = parse_url($appUrl);
        $scheme = $parsedUrl['scheme'] ?? 'http';
        $backendHost = $parsedUrl['host'] ?? 'localhost';

        if ($backendHost === 'localhost' || $backendHost === '127.0.0.1') {
            // Con network host e tunnel SSH, localhost/127.0.0.1 del container è l'host stesso.
            $backendHost = '127.0.0.1';
        }

        return $scheme . '://' . $backendHost . ':' . $backendPort;
    }

    public function ensurePlayerVolume(Player $player): string
    {
        $volumeName = $this->resolvePlayerVolumeName($player);
        $this->executeRemoteDockerCommand(['volume', 'create', $volumeName]);

        if (Schema::hasColumn('players', 'docker_volume_name') && (($player->docker_volume_name ?? null) !== $volumeName)) {
            $player->forceFill(['docker_volume_name' => $volumeName])->saveQuietly();
        } elseif (!Schema::hasColumn('players', 'docker_volume_name')) {
            \Log::warning('Colonna players.docker_volume_name non presente: volume creato ma nome non salvato su DB', [
                'player_id' => $player->id,
                'volume_name' => $volumeName,
            ]);
        }

        return $volumeName;
    }

    private function playerVolumeMount(Player $player): array
    {
        return [
            'source' => $this->resolvePlayerVolumeName($player),
            'target' => '/data',
        ];
    }

    private function playerVolumeMountByPlayerId(int $playerId): array
    {
        $player = Player::query()->find($playerId);
        if ($player) {
            return $this->playerVolumeMount($player);
        }

        return [
            'source' => 'player_' . $playerId . '_data',
            'target' => '/data',
        ];
    }

    private function createAndMaybeStartCLI(string $name, string $imageName, array $env, array $labels, ?int $wsPort, bool $start, ?array $volume = null): string
    {
        $args = [$start ? 'run' : 'create'];
        if ($start) {
            $args[] = '-d';
        }
        $args[] = '--name';
        $args[] = $name;
        $args[] = '--hostname';
        $args[] = $name;
        // Permette ai container di raggiungere l'host remoto (e quindi il tunnel SSH) tramite host.docker.internal
        $args[] = '--add-host';
        $args[] = 'host.docker.internal:host-gateway';

        $args[] = '--add-host';
        $args[] = 'host.docker.internal:host-gateway';

        // Usiamo network host per poter raggiungere il tunnel SSH su localhost:8085
        $args[] = '--network';
        $args[] = 'host';

        foreach ($env as $e) {
            $args[] = '-e';
            $args[] = $e;
        }

        foreach ($labels as $k => $v) {
            $args[] = '-l';
            $args[] = "$k=$v";
        }

        if (is_array($volume) && !empty($volume['source']) && !empty($volume['target'])) {
            $args[] = '-v';
            $args[] = $volume['source'] . ':' . $volume['target'];
        }

        $args[] = $imageName;


        // Ritorniamo l'ID container (l'output di `docker run -d` o `docker create` è per l'appunto l'ID del container)
        // Rimuovendo i ritorni a capo per evitare bug nel salvataggio.
        return $this->executeRemoteDockerCommand($args);
    }

    private function playerGroupingLabels(int $playerId, string $service): array
    {
        $project = 'player_' . $playerId;

        return [
            'com.docker.compose.project' => $project,
            'com.docker.compose.service' => $service,
            'game.player.group' => $project,
        ];
    }

    private function resolvePlayerVolumeName(Player $player): string
    {
        $existingVolume = trim((string) ($player->docker_volume_name ?? ''));
        if ($existingVolume !== '') {
            return $existingVolume;
        }

        return 'player_' . $player->id . '_data';
    }

    private function getPlayerContainers(Player $player)
    {
        $player = Player::query()->find($player->id) ?? $player;
        $entityIds = Entity::query()
            ->whereHas('specie', function ($query) use ($player) {
                $query->where('player_id', $player->id);
            })
            ->pluck('id')
            ->toArray();
        $elementHasPositionIds = ElementHasPosition::query()
            ->where('player_id', $player->id)
            ->pluck('id')
            ->toArray();

        $mapDetailId = (int) ($player->map_detail_id ?? 0);

        return Container::query()
            ->where(function ($q) use ($entityIds, $mapDetailId, $player, $elementHasPositionIds) {
                if (!empty($entityIds)) {
                    $q->orWhere(function ($sq2) use ($entityIds) {
                        $sq2->where('parent_type', Container::PARENT_TYPE_ENTITY)
                            ->whereIn('parent_id', $entityIds);
                    });
                }
                if ($mapDetailId > 0) {
                    $q->orWhere(function ($sq2) use ($mapDetailId) {
                        $sq2->where('parent_type', Container::PARENT_TYPE_MAP)
                            ->where('parent_id', $mapDetailId);
                    });
                    $q->orWhere(function ($sq2) use ($mapDetailId) {
                        $sq2->where('parent_type', Container::PARENT_TYPE_CHIMICAL_ELEMENT)
                            ->where('parent_id', $mapDetailId);
                    });
                }
                $q->orWhere(function ($sq2) use ($player) {
                    $sq2->where('parent_type', Container::PARENT_TYPE_OBJECTIVE)
                        ->where('parent_id', $player->id);
                })->orWhere(function ($sq2) use ($player) {
                    $sq2->where('parent_type', Container::PARENT_TYPE_PLAYER)
                        ->where('parent_id', $player->id);
                })->orWhere(function ($sq2) use ($player) {
                    $sq2->where('parent_type', Container::PARENT_TYPE_CACHE_SYNC)
                        ->where('parent_id', $player->id);
                });
                $q->orWhere(function ($sq2) use ($player) {
                    $sq2->where('parent_type', Container::PARENT_TYPE_ALERT)
                        ->where('parent_id', $player->id);
                });
                if (!empty($elementHasPositionIds)) {
                    $q->orWhere(function ($sq2) use ($elementHasPositionIds) {
                        $sq2->where('parent_type', Container::PARENT_TYPE_ELEMENT_HAS_POSITION)
                            ->whereIn('parent_id', $elementHasPositionIds);
                    });
                }
                $q->orWhere(function ($sq2) use ($player) {
                    $sq2->where('parent_type', Container::PARENT_TYPE_SCORE)
                        ->where('parent_id', $player->id);
                });
                $q->orWhere(function ($sq2) use ($player) {
                    $sq2->where('parent_type', Container::PARENT_TYPE_EVOLUTION)
                        ->where('parent_id', $player->id);
                });
            })
            ->get();
    }

    private function runComposeOperationForPlayer(Player $player, string $operation): bool
    {
        $project = 'player_' . $player->id;
        try {
            $this->executeRemoteDockerCommand(['compose', '-p', $project, $operation]);
            \Log::info("Operazione docker compose {$operation} completata per stack {$project}");
            return true;
        } catch (\Exception $e) {
            \Log::warning("docker compose {$operation} fallito per stack {$project}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Start a container or all containers of a player using a single docker CLI operation.
     *
     * @param Container|Player $target
     */
    public function startContainer($target): void
    {
        if ($target instanceof Player) {
            $containers = $this->getPlayerContainers($target);
            $containerIds = $containers->pluck('container_id')->filter()->values()->all();

            if (empty($containerIds)) {
                \Log::info("Nessun container trovato per il player {$target->id} durante start");
                return;
            }

            // Un container per volta: un singolo container in stato stale
            // (es. "task already exists") non deve far fallire l'intero batch
            $failed = [];
            foreach ($containerIds as $containerId) {
                try {
                    $this->executeRemoteDockerCommand(['start', $containerId]);
                } catch (\Throwable $e) {
                    $failed[] = $containerId;
                    \Log::error("docker start fallito per container {$containerId} (player {$target->id}): " . $e->getMessage());
                }
            }
            \Log::info("docker start eseguito per il player {$target->id}: " . count($containerIds) . " container, " . count($failed) . " falliti");
            return;
        }

        if ($target instanceof Container) {
            $containerId = (string) $target->container_id;
            if ($containerId === '') {
                \Log::warning('Container senza container_id, skip start', ['container_db_id' => $target->id]);
                return;
            }

            try {
                $this->executeRemoteDockerCommand(['start', $containerId]);
                \Log::info("docker start eseguito per il container {$containerId}");
            } catch (\Exception $e) {
                throw new RuntimeException("Errore durante docker start per il container {$containerId}: " . $e->getMessage());
            }
            return;
        }

        throw new InvalidArgumentException('startContainer accetta Player o Container');
    }

    /**
     * Stop a container or all containers of a player using a single docker CLI operation.
     *
     * @param Container|Player $target
     */
    public function stopContainer($target): void
    {
        if ($target instanceof Player) {
            $containers = $this->getPlayerContainers($target);
            $containerIds = $containers->pluck('container_id')->filter()->values()->all();

            if (empty($containerIds)) {
                \Log::info("Nessun container trovato per il player {$target->id} durante stop");
                return;
            }

            // Un container per volta: una singola chiamata docker stop con
            // tutti gli ID puo' superare i limiti della connessione SSH
            // (docker stop attende il timeout per OGNI container) e un
            // container in errore non deve bloccare gli altri
            $failed = [];
            foreach ($containerIds as $containerId) {
                try {
                    $this->executeRemoteDockerCommand(['stop', $containerId]);
                } catch (\Throwable $e) {
                    $failed[] = $containerId;
                    \Log::error("docker stop fallito per container {$containerId} (player {$target->id}): " . $e->getMessage());
                }
            }
            \Log::info("docker stop eseguito per il player {$target->id}: " . count($containerIds) . " container, " . count($failed) . " falliti");
            return;
        }

        if ($target instanceof Container) {
            $containerId = (string) $target->container_id;
            if ($containerId === '') {
                \Log::warning('Container senza container_id, skip stop', ['container_db_id' => $target->id]);
                return;
            }

            try {
                $this->executeRemoteDockerCommand(['stop', $containerId]);
                \Log::info("docker stop eseguito per il container {$containerId}");
            } catch (\Exception $e) {
                throw new RuntimeException("Errore durante docker stop per il container {$containerId}: " . $e->getMessage());
            }
            return;
        }

        throw new InvalidArgumentException('stopContainer accetta Player o Container');
    }

    /**
     * Start many containers with a single remote docker call.
     *
     * @param array<int, Container> $containers
     */
    public function startContainers(array $containers): void
    {
        $containerIds = [];
        foreach ($containers as $container) {
            if (!$container instanceof Container) {
                continue;
            }

            $containerId = (string) $container->container_id;
            if ($containerId !== '') {
                $containerIds[] = $containerId;
            }
        }

        $containerIds = array_values(array_unique(array_filter($containerIds)));
        if (empty($containerIds)) {
            return;
        }

        $this->executeRemoteDockerCommand(array_merge(['start'], $containerIds));
    }

    /**
     * Stop many containers with a single remote docker call.
     *
     * @param array<int, Container> $containers
     */
    public function stopContainers(array $containers): void
    {
        $containerIds = [];
        foreach ($containers as $container) {
            if (!$container instanceof Container) {
                continue;
            }

            $containerId = (string) $container->container_id;
            if ($containerId !== '') {
                $containerIds[] = $containerId;
            }
        }

        $containerIds = array_values(array_unique(array_filter($containerIds)));
        if (empty($containerIds)) {
            return;
        }

        $this->executeRemoteDockerCommand(array_merge(['stop'], $containerIds));
    }

    /**
     * Restart many containers with a single stop/start sequence.
     *
     * @param array<int, Container> $containers
     */
    public function restartContainers(array $containers): void
    {
        $this->stopContainers($containers);
        $this->startContainers($containers);
    }

    /**
     * Restart a container or all containers of a player using a single docker CLI operation sequence.
     *
     * @param Container|Player $target
     */
    public function restartContainer($target): void
    {
        $this->stopContainer($target);
        $this->startContainer($target);
    }

    public function deleteContainer(Container $container, bool $force = true): void
    {
        $containerId = (string) $container->container_id;
        if ($containerId === '') {
            \Log::warning('Container senza container_id, skip delete', ['container_db_id' => $container->id]);
            return;
        }

        try {
            $args = $force ? ['rm', '-f', $containerId] : ['rm', $containerId];
            $this->executeRemoteDockerCommand($args);
            \Log::info("docker rm eseguito per il container {$containerId}");
        } catch (\Exception $e) {
            \Log::error("Errore durante docker rm per il container {$containerId}: " . $e->getMessage());
        }
    }

    /**
     * Recreate a container from its DB record by deleting it and running the appropriate creation method.
     */
    public function recreateContainer(Container $containerRecord, bool $start = false): ?Container
    {
        $parentType = $containerRecord->parent_type;
        $parentId = $containerRecord->parent_id;

        // 1. Elimina il vecchio container in Docker
        try {
            $this->deleteContainer($containerRecord, true);
        } catch (\Throwable $e) {
            \Log::warning("Errore eliminazione container durante recreation: " . $e->getMessage());
        }

        // 2. Elimina il vecchio record DB
        $containerRecord->delete();

        // 3. Ricrea basandosi sul parent
        return DB::transaction(function() use ($parentType, $parentId, $start) {
            switch ($parentType) {
                case Container::PARENT_TYPE_PLAYER:
                    $player = Player::find($parentId);
                    return $player ? $this->createPlayerContainer($player, $start) : null;

                case Container::PARENT_TYPE_MAP:
                    $mapDetail = MapDetail::find($parentId);
                    $player = Player::where('map_detail_id', $parentId)->first();
                    return ($mapDetail && $player) ? $this->createMapContainer($mapDetail, $player->id, $start) : null;

                case Container::PARENT_TYPE_OBJECTIVE:
                    $player = Player::find($parentId);
                    return $player ? $this->createObjectiveContainer($player, $start) : null;

                case Container::PARENT_TYPE_ENTITY:
                    $entity = Entity::find($parentId);
                    if ($entity && $entity->specie) {
                        return $this->createEntityContainer($entity, (int) $entity->specie->player_id, $start);
                    }
                    return null;

                case Container::PARENT_TYPE_ELEMENT_HAS_POSITION:
                    $element = ElementHasPosition::find($parentId);
                    if ($element) {
                        return $this->createElementHasPositionContainer($element, $start);
                    }
                    return null;

                case Container::PARENT_TYPE_CACHE_SYNC:
                    $player = Player::find($parentId);
                    return $player ? $this->createCacheSyncContainer($player, $start) : null;

                case Container::PARENT_TYPE_CHIMICAL_ELEMENT:
                    $mapDetail = MapDetail::find($parentId);
                    $player = Player::where('map_detail_id', $parentId)->first();
                    return ($mapDetail && $player) ? $this->createChimicalElementContainer($mapDetail, $player->id, $start) : null;

                case Container::PARENT_TYPE_SCORE:
                    $player = Player::find($parentId);
                    return $player ? $this->createScoreContainer($player, $start) : null;

                case Container::PARENT_TYPE_ALERT:
                    $player = Player::find($parentId);
                    return $player ? $this->createAlertContainer($player, $start) : null;

                case Container::PARENT_TYPE_EVOLUTION:
                    $player = Player::find($parentId);
                    return $player ? $this->createEvolutionContainer($player, $start) : null;

                default:
                    return null;
            }
        });
    }

    /**
     * Recreates all containers for a given player.
     */
    public function recreateAllPlayerContainers(Player $player, bool $start = false): array
    {
        $entities = Entity::whereHas('specie', fn($q) => $q->where('player_id', $player->id))->get();
        $elements = ElementHasPosition::where('player_id', $player->id)->get();
        $mapDetail = MapDetail::find($player->map_detail_id);

        // 1. Cancella tutti i container esistenti per questo player
        $existingContainers = Container::query()
            ->where(function ($q) use ($player, $mapDetail, $entities, $elements) {
                // Player container
                $q->orWhere(function ($sq) use ($player) {
                    $sq->where('parent_type', Container::PARENT_TYPE_PLAYER)
                        ->where('parent_id', $player->id);
                });
                
                // Map e ChimicalElement containers
                if ($mapDetail) {
                    $q->orWhere(function ($sq) use ($mapDetail) {
                        $sq->where('parent_type', Container::PARENT_TYPE_MAP)
                            ->where('parent_id', $mapDetail->id);
                    });
                    $q->orWhere(function ($sq) use ($mapDetail) {
                        $sq->where('parent_type', Container::PARENT_TYPE_CHIMICAL_ELEMENT)
                            ->where('parent_id', $mapDetail->id);
                    });
                }
                
                // Objective, Score, CacheSync, Alert containers
                $q->orWhere(function ($sq) use ($player) {
                    $sq->where('parent_type', Container::PARENT_TYPE_OBJECTIVE)
                        ->where('parent_id', $player->id);
                });
                $q->orWhere(function ($sq) use ($player) {
                    $sq->where('parent_type', Container::PARENT_TYPE_SCORE)
                        ->where('parent_id', $player->id);
                });
                $q->orWhere(function ($sq) use ($player) {
                    $sq->where('parent_type', Container::PARENT_TYPE_CACHE_SYNC)
                        ->where('parent_id', $player->id);
                });
                $q->orWhere(function ($sq) use ($player) {
                    $sq->where('parent_type', Container::PARENT_TYPE_ALERT)
                        ->where('parent_id', $player->id);
                });
                $q->orWhere(function ($sq) use ($player) {
                    $sq->where('parent_type', Container::PARENT_TYPE_EVOLUTION)
                        ->where('parent_id', $player->id);
                });
                
                // Entity containers
                if ($entities->isNotEmpty()) {
                    $entityIds = $entities->pluck('id')->toArray();
                    $q->orWhere(function ($sq) use ($entityIds) {
                        $sq->where('parent_type', Container::PARENT_TYPE_ENTITY)
                            ->whereIn('parent_id', $entityIds);
                    });
                }
                
                // ElementHasPosition containers
                if ($elements->isNotEmpty()) {
                    $elementIds = $elements->pluck('id')->toArray();
                    $q->orWhere(function ($sq) use ($elementIds) {
                        $sq->where('parent_type', Container::PARENT_TYPE_ELEMENT_HAS_POSITION)
                            ->whereIn('parent_id', $elementIds);
                    });
                }
            })
            ->get();

        // Ferma e cancella tutti i container
        foreach ($existingContainers as $container) {
            try {
                $this->stopContainer($container);
            } catch (\Throwable $e) {
                \Log::warning("Errore stop container durante recreate all: " . $e->getMessage());
            }
            try {
                $this->deleteContainer($container, true);
            } catch (\Throwable $e) {
                \Log::warning("Errore delete container durante recreate all: " . $e->getMessage());
            }
            $container->delete();
        }

        // 2. Ricrea tutti i container da zero
        $newContainers = [];

        if ($mapDetail) {
            $newContainers[] = $this->createMapContainer($mapDetail, $player->id, $start);
            $newContainers[] = $this->createChimicalElementContainer($mapDetail, $player->id, $start);
            $newContainers[] = $this->createScoreContainer($player, $start);
        }

        $newContainers[] = $this->createPlayerContainer($player, $start);
        $newContainers[] = $this->createObjectiveContainer($player, $start);
        $newContainers[] = $this->createCacheSyncContainer($player, $start);
        $newContainers[] = $this->createAlertContainer($player, $start);
        $newContainers[] = $this->createEvolutionContainer($player, $start);

        foreach ($entities as $entity) {
            $newContainers[] = $this->createEntityContainer($entity, $player->id, $start);
        }

        foreach ($elements as $element) {
            $newContainers[] = $this->createElementHasPositionContainer($element, $start);
        }

        return array_filter($newContainers);
    }

    /**
     * Return the last lines of the container logs.
     */
    public function getContainerLogs(Container $container, int $tail = 200): string
    {
        $containerId = (string) $container->container_id;
        if ($containerId === '') {
            throw new RuntimeException('Container senza container_id, impossibile leggere i log');
        }

        return $this->executeRemoteDockerCommand([
            'logs',
            '--tail',
            (string) max(1, $tail),
            $containerId,
        ]);
    }

    /**
     * Return the raw docker inspect payload for a container.
     *
     * @return array<mixed>
     */
    public function inspectContainer(Container $container): array
    {
        $containerId = (string) $container->container_id;
        if ($containerId === '') {
            throw new RuntimeException('Container senza container_id, impossibile ispezionare');
        }

        $output = $this->executeRemoteDockerCommand(['inspect', $containerId]);
        $decoded = json_decode($output, true);

        if (!is_array($decoded) || empty($decoded[0]) || !is_array($decoded[0])) {
            throw new RuntimeException('Risposta inspect non valida per il container ' . $containerId);
        }

        return $decoded[0];
    }

    /**
     * Execute a shell command inside the container.
     */
    public function execContainerCommand(Container $container, string $command): string
    {
        $containerId = (string) $container->container_id;
        if ($containerId === '') {
            throw new RuntimeException('Container senza container_id, impossibile eseguire comandi');
        }

        $command = trim($command);
        if ($command === '') {
            throw new InvalidArgumentException('Comando exec vuoto');
        }

        return $this->executeRemoteDockerCommand([
            'exec',
            $containerId,
            'sh',
            '-lc',
            $command,
        ]);
    }

    /**
     * Return the current Docker status for the given containers.
     *
     * @param array<int, string> $containerIds
     * @return array<string, string>
     */
    public function getContainerStatuses(array $containerIds): array
    {
        $containerIds = array_values(array_unique(array_filter(array_map('strval', $containerIds))));
        if (empty($containerIds)) {
            return [];
        }

        try {
            $output = $this->executeRemoteDockerCommand(['ps', '-a', '--format={{.ID}}::{{.State}}']);

            $statuses = [];
            foreach (preg_split('/\\r\\n|\\r|\\n/', trim($output)) as $line) {
                if ($line === '') {
                    continue;
                }

                [$id, $status] = array_pad(explode('::', $line, 2), 2, 'unknown');
                $id = strtolower(trim($id));
                $status = strtolower(trim($status));
                if ($id === '') {
                    continue;
                }

                $statuses[$id] = $status !== '' ? $status : 'unknown';
            }

            $resolved = [];
            foreach ($containerIds as $containerId) {
                $prefix = strtolower(substr($containerId, 0, 12));
                $resolved[$containerId] = $statuses[$prefix] ?? 'unknown';
            }

            return $resolved;
        } catch (\Throwable $e) {
            \Log::warning('Bulk docker status fetch failed, falling back to per-container ps lookup', [
                'error' => $e->getMessage(),
            ]);
        }

        $statuses = [];
        foreach ($containerIds as $containerId) {
            try {
                $output = $this->executeRemoteDockerCommand(['ps', '-a', '--filter', 'id=' . $containerId, '--format={{.ID}}::{{.State}}']);
                $line = trim($output);
                if ($line === '') {
                    $statuses[$containerId] = 'unknown';
                    continue;
                }

                [$id, $status] = array_pad(explode('::', $line, 2), 2, 'unknown');
                $id = strtolower(trim($id));
                $status = strtolower(trim($status));
                $statuses[$id !== '' ? $id : strtolower(substr($containerId, 0, 12))] = $status !== '' ? $status : 'unknown';
            } catch (\Throwable $e) {
                $statuses[$containerId] = 'unknown';
            }
        }

        $resolved = [];
        foreach ($containerIds as $containerId) {
            $prefix = strtolower(substr($containerId, 0, 12));
            $resolved[$containerId] = $statuses[$prefix] ?? $statuses[$containerId] ?? 'unknown';
        }

        return $resolved;
    }

    public function sendMessageToContainer(Container $container, array $payloadData): bool
    {
        if (!$container->ws_port) {
            \Log::warning("Il container {$container->name} non ha una ws_port assegnata.");
            return false;
        }

        $host = (string) config('remote_docker.docker_host_ip');
        $wsUrl = "ws://{$host}:{$container->ws_port}";

        try {
            $client = new Client($wsUrl, [
                'timeout' => 5,
            ]);

            $client->text(json_encode($payloadData));
            $client->close();

            return true;
        } catch (\Throwable $e) {
            \Log::error("Impossibile connettersi al Websocket remoto {$wsUrl}: " . $e->getMessage());
            return false;
        }
    }

    public function writePlayerVolumeFile(Player $player, string $relativePath, string $contents): void
    {
        $this->writeMultipleFilesToPlayerVolume($player, [$relativePath => $contents]);
    }

    /**
     * Scrive più file nel volume del player in un'unica operazione SSH/Docker.
     * Molto più veloce per scritture multiple.
     */
    public function writeMultipleFilesToPlayerVolume(Player $player, array $files): void
    {
        if (empty($files)) {
            return;
        }

        $this->ensurePlayerVolume($player);
        $this->ensureImageExists('player:latest');

        $playerContainer = $this->getPlayerContainer($player);
        $containerId = $playerContainer ? (string) $playerContainer->container_id : null;

        // Creiamo un archivio TAR localmente
        $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'docker_tar_' . uniqid();
        mkdir($tempDir, 0777, true);
        
        try {
            foreach ($files as $path => $content) {
                $normalizedPath = $this->normalizeVolumeRelativePath($path);
                $fullPath = $tempDir . DIRECTORY_SEPARATOR . $normalizedPath;
                $dir = dirname($fullPath);
                if (!is_dir($dir)) {
                    mkdir($dir, 0777, true);
                }
                file_put_contents($fullPath, $content);
            }

            $archivePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'archive_' . uniqid() . '.tar';
            
            // Creazione TAR (compatibile con Windows e Linux)
            $processTar = new Process(['tar', '-cf', $archivePath, '-C', $tempDir, '.']);
            $processTar->run();

            if (!$processTar->isSuccessful()) {
                throw new \RuntimeException("Errore nella creazione dell'archivio TAR locale: " . $processTar->getErrorOutput());
            }

            $tarContents = file_get_contents($archivePath);
            $tarCommand = "tar -xf - -C /data";

            if ($containerId) {
                $this->executeRemoteDockerCommandWithInput([
                    'exec', '-i', $containerId, 'sh', '-c', $tarCommand
                ], $tarContents);
            } else {
                $this->executeRemoteDockerCommandWithInput([
                    'run', '--rm', '-i', '-v', $this->resolvePlayerVolumeName($player) . ':/data', 'player:latest', 'sh', '-c', $tarCommand
                ], $tarContents);
            }
            
            @unlink($archivePath);
        } finally {
            $this->recursiveDelete($tempDir);
        }

        \Log::info('Scrittura batch completata nel volume player', [
            'player_id' => $player->id,
            'files_count' => count($files),
        ]);
    }

    private function recursiveDelete(string $dir): void
    {
        if (!is_dir($dir)) return;
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            (is_dir("$dir" . DIRECTORY_SEPARATOR . "$file")) ? $this->recursiveDelete("$dir" . DIRECTORY_SEPARATOR . "$file") : unlink("$dir" . DIRECTORY_SEPARATOR . "$file");
        }
        rmdir($dir);
    }

    public function readPlayerVolumeFile(Player $player, string $relativePath): ?string
    {
        $this->ensurePlayerVolume($player);

        $filePath = $this->normalizeVolumeRelativePath($relativePath);
        \Log::info('Lettura file dal volume player', [
            'player_id' => $player->id,
            'volume_name' => $this->resolvePlayerVolumeName($player),
            'path' => $filePath,
        ]);

        try {
            $catCommand = '[ -f /data/' . $filePath . ' ] && cat /data/' . $filePath . ' || true';
            $playerContainer = $this->getPlayerContainer($player);
            if ($playerContainer !== null) {
                try {
                    $output = $this->executeRemoteDockerCommand([
                        'exec',
                        (string) $playerContainer->container_id,
                        'sh',
                        '-lc',
                        $catCommand,
                    ]);
                } catch (\Throwable $e) {
                    \Log::warning('Lettura via docker exec fallita, fallback a docker run con alpine', [
                        'player_id' => $player->id,
                        'container_id' => $playerContainer->container_id,
                        'path' => $filePath,
                        'error' => $e->getMessage(),
                    ]);
                    $output = $this->executeRemoteDockerCommand([
                        'run',
                        '--rm',
                        '-v',
                        $this->resolvePlayerVolumeName($player) . ':/data',
                        'alpine',
                        'sh',
                        '-c',
                        $catCommand,
                    ]);
                }
            } else {
                $output = $this->executeRemoteDockerCommand([
                    'run',
                    '--rm',
                    '-v',
                    $this->resolvePlayerVolumeName($player) . ':/data',
                    'alpine',
                    'sh',
                    '-c',
                    $catCommand,
                ]);
            }
        } catch (\Throwable $e) {
            \Log::warning('Impossibile leggere il file del volume player', [
                'player_id' => $player->id,
                'path' => $filePath,
                'error' => $e->getMessage(),
            ]);
            return null;
        }

        return $output === '' ? null : $output;
    }

    public function deletePlayerVolumeFile(Player $player, string $relativePath): void
    {
        $this->ensurePlayerVolume($player);
        $this->ensureImageExists('player:latest');

        $filePath = $this->normalizeVolumeRelativePath($relativePath);
        \Log::info('Cancellazione file dal volume player', [
            'player_id' => $player->id,
            'volume_name' => $this->resolvePlayerVolumeName($player),
            'path' => $filePath,
        ]);

        $playerContainer = $this->getPlayerContainer($player);
        if ($playerContainer !== null) {
            try {
                $this->executeRemoteDockerCommand([
                    'exec',
                    (string) $playerContainer->container_id,
                    'sh',
                    '-lc',
                    'rm -f /data/' . $filePath,
                ]);
                return;
            } catch (\Throwable $e) {
                \Log::warning('Cancellazione via docker exec fallita, fallback a docker run', [
                    'player_id' => $player->id,
                    'container_id' => $playerContainer->container_id,
                    'path' => $filePath,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->executeRemoteDockerCommand([
            'run',
            '--rm',
            '--entrypoint',
            'sh',
            '-v',
            $this->resolvePlayerVolumeName($player) . ':/data',
            'player:latest',
            '-lc',
            'rm -f /data/' . $filePath,
        ]);
    }

    /**
     * Return a flat list of files stored in the player's Docker volume.
     *
     * @return array<int, array{path:string,size:int}>
     */
    public function listPlayerVolumeFiles(Player $player, int $maxDepth = 4): array
    {
        $this->ensurePlayerVolume($player);

        \Log::info('Listing file del volume player', [
            'player_id' => $player->id,
            'volume_name' => $this->resolvePlayerVolumeName($player),
            'max_depth' => max(1, $maxDepth),
        ]);

        // Use ls -la approach to avoid shell variable escaping issues on Windows
        $listCommand = 'ls -la /data/object-cache/ 2>/dev/null';
        $playerContainer = $this->getPlayerContainer($player);
        $output = '';

        try {
            if ($playerContainer !== null) {
                try {
                    $output = $this->executeRemoteDockerCommand([
                        'exec',
                        (string) $playerContainer->container_id,
                        'ls',
                        '-la',
                        '/data/object-cache/',
                    ]);
                } catch (\Throwable $e) {
                    \Log::warning('Listing via docker exec fallito, fallback a docker run con alpine', [
                        'player_id' => $player->id,
                        'container_id' => $playerContainer->container_id,
                        'error' => $e->getMessage(),
                    ]);
                    $output = $this->executeRemoteDockerCommand([
                        'run',
                        '--rm',
                        '-v',
                        $this->resolvePlayerVolumeName($player) . ':/data',
                        'alpine',
                        'ls',
                        '-la',
                        '/data/object-cache/',
                    ]);
                }
            } else {
                $output = $this->executeRemoteDockerCommand([
                    'run',
                    '--rm',
                    '-v',
                    $this->resolvePlayerVolumeName($player) . ':/data',
                    'alpine',
                    'ls',
                    '-la',
                    '/data/object-cache/',
                ]);
            }
        } catch (\Throwable $e) {
            // Directory might not exist
            \Log::warning('Volume listing fallito completamente', [
                'player_id' => $player->id,
                'error' => $e->getMessage(),
            ]);
            return [];
        }

        $files = [];
        foreach (preg_split('/\\r\\n|\\r|\\n/', trim($output)) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, 'total')) {
                continue;
            }

            // ls -la format: permissions links owner group size month day time filename
            $parts = preg_split('/\s+/', $line, 9);
            if (count($parts) < 9) {
                continue;
            }

            $filename = $parts[8];
            if ($filename === '.' || $filename === '..') {
                continue;
            }

            $size = (int) ($parts[4] ?? 0);
            $files[] = [
                'path' => 'object-cache/' . $filename,
                'size' => $size,
            ];
        }

        \Log::info('Listing file del volume player completato', [
            'player_id' => $player->id,
            'volume_name' => $this->resolvePlayerVolumeName($player),
            'count' => count($files),
        ]);

        return $files;
    }

    public function getPlayerVolumeFileInfo(Player $player, string $relativePath): ?array
    {
        $this->ensurePlayerVolume($player);

        $filePath = $this->normalizeVolumeRelativePath($relativePath);

        try {
            $content = $this->readPlayerVolumeFile($player, $filePath);
        } catch (\Throwable $e) {
            \Log::warning('Impossibile leggere metadata del file del volume player', [
                'player_id' => $player->id,
                'path' => $filePath,
                'error' => $e->getMessage(),
            ]);
            return null;
        }

        if ($content === null) {
            return null;
        }

        return [
            'path' => $filePath,
            'size' => strlen($content),
        ];
    }

    private function executeRemoteDockerCommandWithInput(array $dockerArgs, ?string $stdin = null): string
    {
        $dockerCmd = 'docker ' . implode(' ', array_map('escapeshellarg', $dockerArgs));

        // For large stdin payloads, use scp + remote execution to avoid plink stdin issues on Windows
        if ($stdin !== null && strlen($stdin) > 65536) {
            return $this->executeRemoteDockerCommandWithScp($dockerArgs, $stdin);
        }

        $process = new Process([
            'gcloud', 'compute', 'ssh',
            '--zone', config('remote_docker.gcloud_zone'),
            config('remote_docker.gcloud_instance'),
            '--project', config('remote_docker.gcloud_project'),
            '--tunnel-through-iap',
            '--command', $dockerCmd,
        ]);

        $process->setTimeout(300);
        $env = getenv();
        if (is_array($env)) {
            $env['CLOUDSDK_PYTHON'] = 'C:\\Python314\\python.exe';
            $process->setEnv($env);
        }
        if ($stdin !== null) {
            $process->setInput($stdin);
        }
        $process->run();

        if (!$process->isSuccessful()) {
            throw new RuntimeException("Comando Docker remoto fallito ($dockerCmd): " . trim($process->getErrorOutput() ?: $process->getOutput()));
        }

        return trim($process->getOutput());
    }

    /**
     * For large stdin: copy file via scp, then run docker command reading from file.
     */
    private function executeRemoteDockerCommandWithScp(array $dockerArgs, string $stdin): string
    {
        $tempLocal = tempnam(sys_get_temp_dir(), 'docker_stdin_');
        file_put_contents($tempLocal, $stdin);

        $remotePath = '/tmp/docker_stdin_' . basename($tempLocal);

        try {
            // Step 1: Copy file to remote
            $scpProcess = new Process([
                'gcloud', 'compute', 'scp',
                '--zone', config('remote_docker.gcloud_zone'),
                '--project', config('remote_docker.gcloud_project'),
                '--tunnel-through-iap',
                $tempLocal,
                config('remote_docker.gcloud_instance') . ':' . $remotePath,
            ]);
            $scpProcess->setTimeout(300);
            $env = getenv();
            if (is_array($env)) {
                $env['CLOUDSDK_PYTHON'] = 'C:\\Python314\\python.exe';
                $scpProcess->setEnv($env);
            }
            $scpProcess->run();

            if (!$scpProcess->isSuccessful()) {
                throw new RuntimeException("SCP fallito: " . trim($scpProcess->getErrorOutput() ?: $scpProcess->getOutput()));
            }

            // Step 2: Run docker command with cat piped in
            // Replace '-i' flag and pipe from file
            $dockerArgsStr = implode(' ', array_map('escapeshellarg', $dockerArgs));
            $remoteCmd = "cat {$remotePath} | docker {$dockerArgsStr} && rm -f {$remotePath}";

            $sshProcess = new Process([
                'gcloud', 'compute', 'ssh',
                '--zone', config('remote_docker.gcloud_zone'),
                config('remote_docker.gcloud_instance'),
                '--project', config('remote_docker.gcloud_project'),
                '--tunnel-through-iap',
                '--command', $remoteCmd,
            ]);
            $sshProcess->setTimeout(300);
            $env2 = getenv();
            if (is_array($env2)) {
                $env2['CLOUDSDK_PYTHON'] = 'C:\\Python314\\python.exe';
                $sshProcess->setEnv($env2);
            }
            $sshProcess->run();

            if (!$sshProcess->isSuccessful()) {
                throw new RuntimeException("Comando Docker remoto fallito: " . trim($sshProcess->getErrorOutput() ?: $sshProcess->getOutput()));
            }

            return trim($sshProcess->getOutput());
        } finally {
            @unlink($tempLocal);
        }
    }

    private function normalizeVolumeRelativePath(string $relativePath): string
    {
        $relativePath = str_replace('\\', '/', trim($relativePath));
        $relativePath = ltrim($relativePath, '/');

        if ($relativePath === '') {
            throw new InvalidArgumentException('Il path del volume non può essere vuoto.');
        }

        $segments = explode('/', $relativePath);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException('Il path del volume non è valido.');
            }
        }

        return implode('/', $segments);
    }

    public function getPlayerContainer(Player $player): ?Container
    {
        return Container::query()
            ->where('parent_type', Container::PARENT_TYPE_PLAYER)
            ->where('parent_id', $player->id)
            ->first();
    }

    /**
     * Recupera le statistiche di utilizzo risorse di più container in una singola operazione.
     */
    public function getContainerStatsBulk(array $containerIds): array
    {
        $containerIds = array_values(array_unique(array_filter(array_map('strval', $containerIds))));
        if (empty($containerIds)) {
            return [];
        }

        try {
            // Usiamo un separatore custom invece del JSON per evitare problemi di escaping delle virgolette su SSH
            $format = '{{.Container}}::{{.CPUPerc}}::{{.MemUsage}}::{{.MemPerc}}::{{.NetIO}}::{{.BlockIO}}::{{.PIDs}}';
            $args = array_merge(['stats', '--no-stream', '--format', $format], $containerIds);
            $output = $this->executeRemoteDockerCommand($args);

            $stats = [];
            foreach (preg_split('/\r\n|\r|\n/', trim($output)) as $line) {
                if ($line === '') continue;
                
                $parts = explode('::', $line);
                if (count($parts) >= 7) {
                    $containerName = trim($parts[0]);
                    $stats[$containerName] = [
                        'container' => $containerName,
                        'cpu'       => trim($parts[1]),
                        'mem'       => trim($parts[2]),
                        'mem_perc'  => trim($parts[3]),
                        'net'       => trim($parts[4]),
                        'block'     => trim($parts[5]),
                        'pids'      => trim($parts[6]),
                    ];
                }
            }
            
            $resolved = [];
            foreach ($containerIds as $id) {
                $match = $stats[$id] ?? null;
                if (!$match) {
                    $prefix = substr($id, 0, 12);
                    foreach($stats as $sId => $sData) {
                        if (str_starts_with($sId, $prefix)) {
                            $match = $sData;
                            break;
                        }
                    }
                }
                $resolved[$id] = $match ?: [];
            }

            return $resolved;
        } catch (\Throwable $e) {
            \Log::error("Errore nel recupero bulk stats: " . $e->getMessage());
            return array_fill_keys($containerIds, []);
        }
    }

    /**
     * Recupera le statistiche di utilizzo risorse di un container.
     */
    public function getContainerStats(string $containerId): array
    {
        try {
            $format = '{{.Container}}::{{.CPUPerc}}::{{.MemUsage}}::{{.MemPerc}}::{{.NetIO}}::{{.BlockIO}}::{{.PIDs}}';
            $output = $this->executeRemoteDockerCommand([
                'stats',
                '--no-stream',
                '--format',
                $format,
                $containerId
            ]);
            
            $parts = explode('::', trim($output));
            if (count($parts) >= 7) {
                return [
                    'container' => trim($parts[0]),
                    'cpu'       => trim($parts[1]),
                    'mem'       => trim($parts[2]),
                    'mem_perc'  => trim($parts[3]),
                    'net'       => trim($parts[4]),
                    'block'     => trim($parts[5]),
                    'pids'      => trim($parts[6]),
                ];
            }
            return [];
        } catch (\Throwable $e) {
            \Log::error("Errore nel recupero stats per il container $containerId: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Recupera lo stato attuale di un container (running, exited, etc).
     */
    public function getContainerStatus(string $containerId): string
    {
        try {
            return strtolower(trim($this->executeRemoteDockerCommand([
                'inspect',
                '--format={{.State.Status}}',
                $containerId
            ])));
        } catch (\Throwable $e) {
            return 'not_found';
        }
    }

    /**
     * Avvia un container tramite il suo ID o nome Docker.
     */
    public function startContainerById(string $containerId): void
    {
        $this->executeRemoteDockerCommand(['start', $containerId]);
    }

    /**
     * Ferma un container tramite il suo ID o nome Docker.
     */
    public function stopContainerById(string $containerId): void
    {
        $this->executeRemoteDockerCommand(['stop', $containerId]);
    }

    /**
     * Riavvia un container tramite il suo ID o nome Docker.
     */
    public function restartContainerById(string $containerId): void
    {
        $this->executeRemoteDockerCommand(['restart', $containerId]);
    }
}
