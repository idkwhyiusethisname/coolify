<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Services\ServerProcesses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use OpenApi\Attributes as OA;
use RuntimeException;

class ServerProcessesController extends Controller
{
    /**
     * The server of the token's team, or the error response. Command lines and logs can hold
     * secrets, so every endpoint needs the `update` permission on the server.
     */
    private function server(string $uuid, bool $requireFunctional = true): Server|JsonResponse
    {
        $teamId = getTeamIdFromToken();
        if (is_null($teamId)) {
            return invalidTokenResponse();
        }
        $server = Server::whereTeamId($teamId)->whereUuid($uuid)->first();
        if (! $server) {
            return response()->json(['message' => 'Server not found.'], 404);
        }
        $this->authorize('update', $server);
        if ($requireFunctional && ! $server->isFunctional()) {
            return response()->json(['message' => 'The server is not reachable. Validate the server first.'], 400);
        }

        return $server;
    }

    #[OA\Get(
        summary: 'List server processes',
        description: 'The containers and the busiest host processes of a server with their CPU and memory use, each linked to the Coolify resource that runs it. Command lines can hold secrets: requires the `read:sensitive` ability.',
        path: '/servers/{uuid}/processes',
        operationId: 'list-server-processes',
        security: [['bearerAuth' => []]],
        tags: ['Servers'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, description: 'Server UUID', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Usage of the server, its containers, and its host processes.',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'host', type: 'object', nullable: true, properties: [
                            new OA\Property(property: 'cpu_count', type: 'integer'),
                            new OA\Property(property: 'cpu_percent', type: 'number', description: 'Current CPU use of the whole server, measured over one second.'),
                            new OA\Property(property: 'memory_total_bytes', type: 'integer'),
                            new OA\Property(property: 'memory_used_bytes', type: 'integer'),
                            new OA\Property(property: 'memory_percent', type: 'number'),
                            new OA\Property(property: 'load', type: 'array', items: new OA\Items(type: 'number')),
                        ]),
                        new OA\Property(property: 'containers', type: 'array', items: new OA\Items(ref: '#/components/schemas/ServerContainerUsage')),
                        new OA\Property(property: 'processes', type: 'array', items: new OA\Items(ref: '#/components/schemas/ServerProcessUsage')),
                        new OA\Property(property: 'error', type: 'string', nullable: true, description: 'Always null in a 200 response. A 400 response for a server that is not reachable sets it.'),
                    ]
                )
            ),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 400, ref: '#/components/responses/400'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ],
    )]
    #[OA\Schema(
        schema: 'ServerProcessResource',
        type: 'object',
        nullable: true,
        description: 'The Coolify resource that runs the container. `system` is a container of Coolify itself (proxy, Sentinel).',
        properties: [
            new OA\Property(property: 'type', type: 'string', enum: ['application', 'service', 'database', 'system']),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'uuid', type: 'string', nullable: true),
            new OA\Property(property: 'link', type: 'string', nullable: true),
            new OA\Property(property: 'part', type: 'string', nullable: true, description: 'The service part, or the preview of an application.'),
            new OA\Property(property: 'project', type: 'string', nullable: true),
            new OA\Property(property: 'environment', type: 'string', nullable: true),
        ]
    )]
    #[OA\Schema(
        schema: 'ServerContainerUsage',
        type: 'object',
        properties: [
            new OA\Property(property: 'id', type: 'string'),
            new OA\Property(property: 'short_id', type: 'string'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'image', type: 'string'),
            new OA\Property(property: 'state', type: 'string', example: 'running'),
            new OA\Property(property: 'status', type: 'string', example: 'Up 3 hours'),
            new OA\Property(property: 'cpu_percent', type: 'number', description: 'As docker stats gives it: 100 is one full core.'),
            new OA\Property(property: 'cpu_percent_of_host', type: 'number', description: 'Share of all cores of the server.'),
            new OA\Property(property: 'memory_bytes', type: 'integer'),
            new OA\Property(property: 'memory_limit_bytes', type: 'integer'),
            new OA\Property(property: 'memory_percent', type: 'number', description: 'Share of the memory limit of the container.'),
            new OA\Property(property: 'memory_percent_of_host', type: 'number'),
            new OA\Property(property: 'instance', type: 'boolean', description: 'A container of this Coolify instance. Actions refuse it.'),
            new OA\Property(property: 'resource', ref: '#/components/schemas/ServerProcessResource'),
        ]
    )]
    #[OA\Schema(
        schema: 'ServerProcessUsage',
        type: 'object',
        properties: [
            new OA\Property(property: 'pid', type: 'integer'),
            new OA\Property(property: 'parent_pid', type: 'integer'),
            new OA\Property(property: 'user', type: 'string'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'command', type: 'string'),
            new OA\Property(property: 'cpu_percent', type: 'number', description: 'Share of all cores, averaged since the process started.'),
            new OA\Property(property: 'memory_percent', type: 'number'),
            new OA\Property(property: 'memory_bytes', type: 'integer', description: 'Resident memory.'),
            new OA\Property(property: 'elapsed_seconds', type: 'integer'),
            new OA\Property(property: 'started_at', type: 'string', example: 'Thu Dec 17 08:00:00 2026', description: 'Start time of the process. Send it to the signal endpoint.'),
            new OA\Property(property: 'instance', type: 'boolean', description: 'The process runs in a container of this Coolify instance and cannot be signaled.'),
            new OA\Property(property: 'container_id', type: 'string', nullable: true),
            new OA\Property(property: 'container_name', type: 'string', nullable: true),
            new OA\Property(property: 'resource', ref: '#/components/schemas/ServerProcessResource'),
        ]
    )]
    public function index(string $uuid): JsonResponse
    {
        $server = $this->server($uuid, requireFunctional: false);
        if ($server instanceof JsonResponse) {
            return $server;
        }
        if (! $server->isFunctional()) {
            return response()->json(['message' => 'The server is not reachable. Validate the server to read its processes.', 'host' => null, 'containers' => [], 'processes' => [], 'error' => 'The server is not reachable. Validate the server to read its processes.'], 400);
        }

        try {
            return response()->json([...ServerProcesses::for($server)->snapshot(), 'error' => null]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    #[OA\Get(
        summary: 'Investigate a container',
        description: 'Details, the processes inside, and the last log lines of one container on the server. Logs can hold secrets: requires the `read:sensitive` ability.',
        path: '/servers/{uuid}/processes/containers/{container_id}',
        operationId: 'investigate-server-container',
        security: [['bearerAuth' => []]],
        tags: ['Servers'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, description: 'Server UUID', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'container_id', in: 'path', required: true, description: 'Container ID, 12 to 64 hexadecimal characters', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'lines', in: 'query', required: false, description: 'Log lines, 1 to 1000. Default 100.', schema: new OA\Schema(type: 'integer', default: 100)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The container.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 400, ref: '#/components/responses/400'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ],
    )]
    public function showContainer(Request $request, string $uuid, string $containerId): JsonResponse
    {
        $server = $this->server($uuid);
        if ($server instanceof JsonResponse) {
            return $server;
        }

        return $this->run(fn () => response()->json(
            ServerProcesses::for($server)->investigateContainer($containerId, (int) $request->query('lines', 100))
        ));
    }

    #[OA\Post(
        summary: 'Start, stop, restart, or kill a container',
        description: 'Runs the action on one container of the server. Containers of this Coolify instance are refused. Requires the `write` ability.',
        path: '/servers/{uuid}/processes/containers/{container_id}',
        operationId: 'act-on-server-container',
        security: [['bearerAuth' => []]],
        tags: ['Servers'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, description: 'Server UUID', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'container_id', in: 'path', required: true, description: 'Container ID', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['action'],
                properties: [new OA\Property(property: 'action', type: 'string', enum: ServerProcesses::CONTAINER_ACTIONS)],
            ),
        ),
        responses: [
            new OA\Response(response: 200, description: 'The action ran.', content: new OA\JsonContent(properties: [new OA\Property(property: 'message', type: 'string')])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 400, ref: '#/components/responses/400'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ],
    )]
    public function containerAction(Request $request, string $uuid, string $containerId): JsonResponse
    {
        $server = $this->server($uuid);
        if ($server instanceof JsonResponse) {
            return $server;
        }
        $validator = Validator::make($request->all(), ['action' => ['required', 'string', 'in:'.implode(',', ServerProcesses::CONTAINER_ACTIONS)]]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }
        $action = $request->string('action')->value();

        return $this->run(function () use ($server, $containerId, $action) {
            $context = ['team_id' => $server->team_id, 'server_uuid' => $server->uuid, 'container' => $containerId, 'action' => $action];
            auditLog('api.server.container_action_requested', $context);
            ServerProcesses::for($server)->containerAction($containerId, $action);
            auditLog('api.server.container_action', $context);

            return response()->json(['message' => "Container {$action} done."]);
        });
    }

    #[OA\Get(
        summary: 'Investigate a host process',
        description: 'Details and child processes of one process on the server, and the container and resource it belongs to. The environment of the process is never read. Requires the `read:sensitive` ability.',
        path: '/servers/{uuid}/processes/{pid}',
        operationId: 'investigate-server-process',
        security: [['bearerAuth' => []]],
        tags: ['Servers'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, description: 'Server UUID', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'pid', in: 'path', required: true, description: 'Process ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The process.', content: new OA\JsonContent(type: 'object')),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 400, ref: '#/components/responses/400'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ],
    )]
    public function showProcess(string $uuid, string $pid): JsonResponse
    {
        $server = $this->server($uuid);
        if ($server instanceof JsonResponse) {
            return $server;
        }
        if (($invalid = $this->invalidPid($pid)) !== null) {
            return $invalid;
        }

        return $this->run(fn () => response()->json(ServerProcesses::for($server)->investigateProcess((int) $pid)));
    }

    #[OA\Post(
        summary: 'Terminate or kill a host process',
        description: 'Sends SIGTERM (terminate, the default) or SIGKILL to one process on the server. Process 1 is refused. Requires the `write` ability.',
        path: '/servers/{uuid}/processes/{pid}/signal',
        operationId: 'signal-server-process',
        security: [['bearerAuth' => []]],
        tags: ['Servers'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, description: 'Server UUID', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'pid', in: 'path', required: true, description: 'Process ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['started_at'],
                properties: [
                    new OA\Property(property: 'signal', type: 'string', enum: ServerProcesses::SIGNALS, default: 'TERM'),
                    new OA\Property(property: 'started_at', type: 'string', example: 'Thu Dec 17 08:00:00 2026', description: 'The `started_at` of the process in the process list. The signal is refused when the PID now belongs to a process that started at another time.'),
                ],
            ),
        ),
        responses: [
            new OA\Response(response: 200, description: 'The signal was sent.', content: new OA\JsonContent(properties: [new OA\Property(property: 'message', type: 'string')])),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 400, ref: '#/components/responses/400'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ],
    )]
    public function signalProcess(Request $request, string $uuid, string $pid): JsonResponse
    {
        $server = $this->server($uuid);
        if ($server instanceof JsonResponse) {
            return $server;
        }
        if (($invalid = $this->invalidPid($pid)) !== null) {
            return $invalid;
        }
        $validator = Validator::make($request->all(), [
            'signal' => ['sometimes', 'string', 'in:'.implode(',', ServerProcesses::SIGNALS)],
            'started_at' => ['required', 'string', 'regex:'.ServerProcesses::STARTED_AT_PATTERN],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }
        $signal = $request->string('signal', 'TERM')->value();
        $startedAt = $request->string('started_at')->value();
        $pid = (int) $pid;

        return $this->run(function () use ($server, $pid, $signal, $startedAt) {
            $context = ['team_id' => $server->team_id, 'server_uuid' => $server->uuid, 'pid' => $pid, 'signal' => $signal, 'started_at' => $startedAt];
            auditLog('api.server.process_signal_requested', $context);
            ServerProcesses::for($server)->signalProcess($pid, $signal, $startedAt);
            auditLog('api.server.process_signaled', $context);

            return response()->json(['message' => "SIG{$signal} sent to process {$pid}."]);
        });
    }

    /**
     * Turn the errors of ServerProcesses into API responses: bad input is 422, a missing container or
     * process and a refused action are 400.
     *
     * @param  \Closure(): JsonResponse  $callback
     */
    /**
     * A 422 response for a PID outside 1 to 4194304 (the Linux maximum), checked before the cast to int.
     */
    private function invalidPid(string $pid): ?JsonResponse
    {
        if (preg_match('/^[1-9]\d{0,6}$/', $pid) === 1 && (int) $pid <= 4194304) {
            return null;
        }

        return response()->json(['message' => 'Validation failed.', 'errors' => ['pid' => ['Enter a process ID from 1 to 4194304.']]], 422);
    }

    private function run(\Closure $callback): JsonResponse
    {
        try {
            return $callback();
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => 'Validation failed.', 'errors' => ['input' => [$e->getMessage()]]], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }
}
