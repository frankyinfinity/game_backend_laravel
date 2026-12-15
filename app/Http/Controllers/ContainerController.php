<?php

namespace App\Http\Controllers;

use App\Models\Container as DockerContainer;
use App\Models\ElementHasPosition;
use App\Models\Entity;
use App\Models\Player;
use App\Models\Element;
use App\Models\Region;
use App\Custom\Manipulation\ObjectCache;
use App\Services\DockerContainerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\JsonResponse;

class ContainerController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth')->except(['getEvolutionPort']);
    }

    public function index()
    {
        return view('container.index');
    }

    public function listPlayersDataTable(Request $request)
    {
        $query = Player::query()
            ->with(['user', 'mapDetail'])
            ->orderBy('id')
            ->get();

        return datatables($query)
            ->addColumn('user_name', function (Player $player) {
                return $player->user?->name ?? '-';
            })
            ->addColumn('birth_region_name', function (Player $player) {
                return $player->mapDetail?->json_region['name'] ?? (string) ($player->map_detail_id ?? '-');
            })
            ->toJson();
    }

    public function show(Player $player, DockerContainerService $containerService)
    {
        $player->load(['user', 'mapDetail']);
        $containers = [];
        $volume = [];
        $containerTypes = DockerContainer::parentTypeMeta();

        // Get interactive elements for the modal select
        $interactiveElements = Element::where('characteristic', Element::INTERACTIVE)
            ->where('state', Element::STATE_COMPLETED)
            ->with(['elementType'])
            ->orderBy('name')
            ->get();

        // Get map detail dimensions for the selection map
        $regionWidth = 0;
        $regionHeight = 0;
        if ($player->mapDetail) {
            $regionWidth = $player->mapDetail->grid_width;
            $regionHeight = $player->mapDetail->grid_height;
        }

        return view('container.show', compact('player', 'containers', 'volume', 'containerTypes', 'interactiveElements', 'regionWidth', 'regionHeight'));
    }

    public function snapshot(Player $player, DockerContainerService $containerService): JsonResponse
    {
        set_time_limit(120);

        return response()->json([
            'success' => true,
            'containers' => $this->buildContainerPayloads($player, $containerService),
            'updated_at' => now()->toIso8601String(),
        ]);
    }

    public function volumeSnapshot(Player $player, DockerContainerService $containerService): JsonResponse
    {
        set_time_limit(120);

        Log::info('volumeSnapshot chiamato', ['player_id' => $player->id]);

        $payload = $this->buildPlayerVolumePayload($player, $containerService);

        Log::info('volumeSnapshot risultato', ['player_id' => $player->id, 'file_count' => $payload['file_count']]);

        return response()->json([
            'success' => true,
            'volume' => $payload,
        ]);
    }

    public function volumeFile(Player $player, DockerContainerService $containerService): JsonResponse
    {
        $sessionId = trim((string) ($player->actual_session_id ?? ''));
        if ($sessionId === '') {
            return response()->json([
                'success' => false,
                'message' => 'Il player non ha una sessione attiva.',
            ], 422);
        }

        $path = ObjectCache::sessionVolumePath($sessionId);
        $content = $containerService->readPlayerVolumeFile($player, $path);

        if ($content === null) {
            return response()->json([
                'success' => false,
                'message' => 'File non trovato nel volume del player.',
                'path' => $path,
            ], 404);
        }

        $pretty = $content;
        $decoded = json_decode($content, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            $pretty = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $content;
        }

        return response()->json([
            'success' => true,
            'path' => $path,
            'content' => $pretty,
            'raw_content' => $content,
            'size' => strlen($content),
        ]);
    }

    public function listDataTable(Player $player, Request $request)
    {
        $query = $this->playerContainersQuery($player)
            ->orderBy('id')
            ->get();

        return datatables($query)
            ->addColumn('scope', function (DockerContainer $container) use ($player) {
                return $this->describeContainerScope($container, $player);
            })
            ->toJson();
    }

    public function start(DockerContainer $container, DockerContainerService $containerService)
    {
        $containerService->startContainer($container);

        return response()->json(['success' => true]);
    }

    public function stop(DockerContainer $container, DockerContainerService $containerService)
    {
        $containerService->stopContainer($container);

        return response()->json(['success' => true]);
    }

    public function restart(DockerContainer $container, DockerContainerService $containerService)
    {
        $containerService->restartContainer($container);

        return response()->json(['success' => true]);
    }

    public function logs(DockerContainer $container, Request $request, DockerContainerService $containerService): JsonResponse
    {
        $tail = (int) $request->input('tail', 200);

        return response()->json([
            'success' => true,
            'container_id' => $container->id,
            'name' => $container->name,
            'tail' => max(1, $tail),
            'logs' => $containerService->getContainerLogs($container, max(1, $tail)),
        ]);
    }

    public function inspect(DockerContainer $container, DockerContainerService $containerService): JsonResponse
    {
        return response()->json([
            'success' => true,
            'container_id' => $container->id,
            'name' => $container->name,
            'inspect' => $containerService->inspectContainer($container),
        ]);
    }

    public function exec(DockerContainer $container, Request $request, DockerContainerService $containerService): JsonResponse
    {
        $command = (string) $request->input('command', '');

        return response()->json([
            'success' => true,
            'container_id' => $container->id,
            'name' => $container->name,
            'command' => $command,
            'output' => $containerService->execContainerCommand($container, $command),
        ]);
    }

    public function recreate(DockerContainer $container, DockerContainerService $containerService): JsonResponse
    {
        set_time_limit(300);

        try {
            $recreated = $containerService->recreateContainer($container, false);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Ricreazione container fallita: ' . $e->getMessage(),
            ], 500);
        }

        if (!$recreated) {
            return response()->json([
                'success' => false,
                'message' => 'Ricreazione container fallita.',
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Container ricreato con successo.',
            'container' => [
                'id' => $recreated->id,
                'name' => $recreated->name,
                'container_id' => $recreated->container_id,
                'ws_port' => $recreated->ws_port,
            ],
        ]);
    }

    public function recreateAll(Player $player, Request $request, DockerContainerService $containerService): JsonResponse
    {
        ini_set('memory_limit', '-1');
        set_time_limit(300); // 5 minutes timeout

        try {
            $newContainers = $containerService->recreateAllPlayerContainers($player, true);

            return response()->json([
                'success' => true,
                'message' => 'Container ricreati con successo',
                'count' => count($newContainers),
            ]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function bulkAction(Request $request, DockerContainerService $containerService): JsonResponse
    {
        set_time_limit(300); // 5 minutes timeout for bulk operations

        $action = (string) $request->input('action', '');
        $ids = collect((array) $request->input('ids', []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        $containers = DockerContainer::query()
            ->whereIn('id', $ids->all())
            ->get();

        try {
            match ($action) {
                'start' => $containerService->startContainers($containers->all()),
                'stop' => $containerService->stopContainers($containers->all()),
                'restart' => $containerService->restartContainers($containers->all()),
                'recreate' => $containers->each(fn($c) => $containerService->recreateContainer($c, true)),
                default => throw new \InvalidArgumentException('Azione bulk non valida'),
            };
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'action' => $action,
            'count' => $containers->count(),
        ]);
    }

    public function delete(Request $request, DockerContainerService $containerService)
    {
        foreach ((array) $request->input('ids', []) as $id) {
            $container = DockerContainer::query()->find($id);
            if ($container === null) {
                continue;
            }

            try {
                $containerService->deleteContainer($container, true);
            } catch (\Throwable $e) {
                Log::warning('Unable to delete container from admin page', [
                    'container_db_id' => $container->id,
                    'container_id' => $container->container_id,
                    'error' => $e->getMessage(),
                ]);
            }

            $container->delete();
        }

        return response()->json(['success' => true]);
    }

    public function buildContainerPayloads(Player $player, ?DockerContainerService $containerService = null)
    {
        $containers = $this->playerContainersQuery($player)
            ->with('image')
            ->orderBy('id')
            ->get();

        $statuses = [];
        $stats = [];
        if ($containerService !== null) {
            $containerIds = $containers->pluck('container_id')->filter()->values()->all();
            $statuses = $containerService->getContainerStatuses($containerIds);
            $stats = $containerService->getContainerStatsBulk($containerIds);
        }

        return $containers
            ->sortBy(function (DockerContainer $container) {
                return sprintf(
                    '%02d_%s_%s_%06d',
                    $this->containerTypeOrder($container->parent_type),
                    strtolower((string) ($container->scope ?? '')),
                    strtolower((string) ($container->name ?? '')),
                    (int) $container->id
                );
            })
            ->values()
            ->map(function (DockerContainer $container) use ($player, $statuses, $stats) {
                $status = $statuses[$container->container_id] ?? 'unknown';
                $containerStats = $stats[$container->container_id] ?? [];

                return [
                    'id' => $container->id,
                    'name' => $container->name,
                    'parent_type' => $container->parent_type,
                    'type_label' => $this->containerTypeLabel($container->parent_type),
                    'parent_id' => $container->parent_id,
                    'container_id' => $container->container_id,
                    'ws_port' => $container->ws_port,
                    'scope' => $this->describeContainerScope($container, $player),
                    'color' => $this->hexColorToNumeric($this->containerTypeColor($container->parent_type)),
                    'status' => $status,
                    'status_label' => $this->statusLabel($status),
                    'status_color' => $this->statusColor($status),
                    'stats' => $containerStats,
                    'image_version' => $container->image?->version,
                ];
            })->values();
    }

    private function buildPlayerVolumePayload(Player $player, DockerContainerService $containerService): array
    {
        $volumeName = trim((string) ($player->docker_volume_name ?? ''));
        if ($volumeName === '') {
            $volumeName = 'player_' . $player->id . '_data';
        }

        $files = [];
        try {
            $files = $containerService->listPlayerVolumeFiles($player);
        } catch (\Throwable $e) {
            Log::warning('Unable to list player volume files', [
                'player_id' => $player->id,
                'volume_name' => $volumeName,
                'error' => $e->getMessage(),
            ]);
        }

        return [
            'name' => $volumeName,
            'files' => $files,
            'file_count' => count($files),
        ];
    }

    private function playerContainersQuery(Player $player)
    {
        $entityIds = Entity::query()
            ->whereHas('specie', function ($query) use ($player) {
                $query->where('player_id', $player->id);
            })
            ->pluck('id')
            ->all();

        $elementHasPositionIds = ElementHasPosition::query()
            ->where('player_id', $player->id)
            ->pluck('id')
            ->all();

        return DockerContainer::query()
            ->where(function ($query) use ($player, $entityIds, $elementHasPositionIds) {
                $query->where(function ($subQuery) use ($player) {
                    $subQuery->where('parent_type', DockerContainer::PARENT_TYPE_PLAYER)
                        ->where('parent_id', $player->id);
                })
                    ->orWhere(function ($subQuery) use ($player) {
                        $subQuery->where('parent_type', DockerContainer::PARENT_TYPE_MAP)
                            ->where('parent_id', $player->map_detail_id);
                    })
                    ->orWhere(function ($subQuery) use ($player) {
                        $subQuery->where('parent_type', DockerContainer::PARENT_TYPE_CHIMICAL_ELEMENT)
                            ->where('parent_id', $player->map_detail_id);
                    })
                    ->orWhere(function ($subQuery) use ($player) {
                        $subQuery->where('parent_type', DockerContainer::PARENT_TYPE_OBJECTIVE)
                            ->where('parent_id', $player->id);
                    })
                    ->orWhere(function ($subQuery) use ($player) {
                        $subQuery->where('parent_type', DockerContainer::PARENT_TYPE_CACHE_SYNC)
                            ->where('parent_id', $player->id);
                    })
                    ->orWhere(function ($subQuery) use ($player) {
                        $subQuery->where('parent_type', DockerContainer::PARENT_TYPE_SCORE)
                            ->where('parent_id', $player->id);
                    })
                    ->orWhere(function ($subQuery) use ($player) {
                        $subQuery->where('parent_type', DockerContainer::PARENT_TYPE_ALERT)
                            ->where('parent_id', $player->id);
                    })
                    ->orWhere(function ($subQuery) use ($player) {
                        $subQuery->where('parent_type', DockerContainer::PARENT_TYPE_EVOLUTION)
                            ->where('parent_id', $player->id);
                    })
                    ->orWhere(function ($subQuery) use ($entityIds) {
                        $subQuery->where('parent_type', DockerContainer::PARENT_TYPE_ENTITY)
                            ->whereIn('parent_id', $entityIds);
                    })
                    ->orWhere(function ($subQuery) use ($elementHasPositionIds) {
                        $subQuery->where('parent_type', DockerContainer::PARENT_TYPE_ELEMENT_HAS_POSITION)
                            ->whereIn('parent_id', $elementHasPositionIds);
                    });
            });
    }

    private function describeContainerScope(DockerContainer $container, Player $player): string
    {
        return match ($container->parent_type) {
            DockerContainer::PARENT_TYPE_PLAYER => 'Player #' . $player->id,
            DockerContainer::PARENT_TYPE_MAP => 'Map #' . ($player->map_detail_id ?? '-'),
            DockerContainer::PARENT_TYPE_CACHE_SYNC => 'CacheSync #' . $player->id,
            DockerContainer::PARENT_TYPE_CHIMICAL_ELEMENT => 'ChimicalElement #' . ($player->map_detail_id ?? '-'),
            DockerContainer::PARENT_TYPE_SCORE => 'Score #' . $player->id,
            DockerContainer::PARENT_TYPE_ALERT => 'Alert #' . $player->id,
            DockerContainer::PARENT_TYPE_EVOLUTION => 'Evolution #' . $player->id,
            DockerContainer::PARENT_TYPE_ENTITY => 'Entity #' . $container->parent_id,
            DockerContainer::PARENT_TYPE_ELEMENT_HAS_POSITION => 'Element #' . $container->parent_id,
            default => (string) $container->parent_type,
        };
    }

    private function containerTypeColor(string $type): string
    {
        return DockerContainer::parentTypeMeta()[$type]['color'] ?? '#64748b';
    }

    private function containerTypeLabel(string $type): string
    {
        return DockerContainer::parentTypeMeta()[$type]['label'] ?? $type;
    }

    private function containerTypeOrder(string $type): int
    {
        return DockerContainer::parentTypeMeta()[$type]['order'] ?? 9;
    }

    private function hexColorToNumeric(string $hex): int
    {
        return (int) hexdec(ltrim($hex, '#'));
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'running' => 'Running',
            'exited' => 'Exited',
            'paused' => 'Paused',
            'created' => 'Created',
            'restarting' => 'Restarting',
            'dead' => 'Dead',
            default => 'Unknown',
        };
    }

    private function statusColor(string $status): string
    {
        return match ($status) {
            'running' => '#16a34a',
            'exited' => '#dc2626',
            'paused' => '#d97706',
            'created' => '#2563eb',
            'restarting' => '#7c3aed',
            'dead' => '#475569',
            default => '#64748b',
        };
    }

    public function getEvolutionPort(int $playerId): JsonResponse
    {
        $player = Player::find($playerId);
        if (!$player) {
            return response()->json(['success' => false, 'message' => 'Player not found'], 404);
        }

        $containers = $this->buildContainerPayloads($player);
        $evolutionPort = null;

        foreach ($containers as $container) {
            if (isset($container['parent_type']) && $container['parent_type'] === 'Evolution' && isset($container['ws_port'])) {
                $evolutionPort = $container['ws_port'];
                break;
            }
        }

        if ($evolutionPort) {
            return response()->json(['success' => true, 'port' => $evolutionPort]);
        }

        return response()->json(['success' => false, 'message' => 'Evolution container not found']);
    }
}
