<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Services\ServerStorage;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;
use RuntimeException;

class ServerStorageController extends Controller
{
    #[OA\Get(
        summary: 'Get server storage usage',
        description: 'How the disk that holds Docker is used (container writable layers, volumes, images, build cache, Coolify data, other, free), and the size of every container and volume, linked to the resource that runs it.',
        path: '/servers/{uuid}/storage',
        operationId: 'get-server-storage',
        security: [['bearerAuth' => []]],
        tags: ['Servers'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, description: 'Server UUID', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Storage usage of the server.',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'disk', type: 'object', nullable: true, properties: [
                            new OA\Property(property: 'mount', type: 'string', nullable: true),
                            new OA\Property(property: 'size_bytes', type: 'integer'),
                            new OA\Property(property: 'used_bytes', type: 'integer'),
                            new OA\Property(property: 'free_bytes', type: 'integer'),
                            new OA\Property(property: 'used_percent', type: 'number'),
                        ]),
                        new OA\Property(property: 'segments', type: 'array', items: new OA\Items(type: 'object', properties: [
                            new OA\Property(property: 'key', type: 'string', enum: ['containers', 'volumes', 'images', 'build_cache', 'coolify_data', 'other']),
                            new OA\Property(property: 'label', type: 'string'),
                            new OA\Property(property: 'bytes', type: 'integer'),
                            new OA\Property(property: 'percent', type: 'number', description: 'Share of the disk size.'),
                        ])),
                        new OA\Property(property: 'containers', type: 'array', items: new OA\Items(type: 'object', properties: [
                            new OA\Property(property: 'id', type: 'string'),
                            new OA\Property(property: 'name', type: 'string'),
                            new OA\Property(property: 'image', type: 'string'),
                            new OA\Property(property: 'state', type: 'string'),
                            new OA\Property(property: 'writable_bytes', type: 'integer'),
                            new OA\Property(property: 'volume_bytes', type: 'integer'),
                            new OA\Property(property: 'total_bytes', type: 'integer'),
                            new OA\Property(property: 'volumes', type: 'array', items: new OA\Items(type: 'string')),
                            new OA\Property(property: 'resource', ref: '#/components/schemas/ServerProcessResource'),
                        ])),
                        new OA\Property(property: 'volumes', type: 'array', items: new OA\Items(type: 'object', properties: [
                            new OA\Property(property: 'name', type: 'string'),
                            new OA\Property(property: 'bytes', type: 'integer'),
                            new OA\Property(property: 'links', type: 'integer'),
                            new OA\Property(property: 'containers', type: 'array', items: new OA\Items(type: 'string')),
                        ])),
                        new OA\Property(property: 'error', type: 'string', nullable: true, description: 'Always null in a 200 response. A 400 response for a server that is not reachable sets it.'),
                    ]
                )
            ),
            new OA\Response(response: 400, ref: '#/components/responses/400'),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ],
    )]
    public function show(string $uuid): JsonResponse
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
        if (! $server->isFunctional()) {
            return response()->json(['message' => 'The server is not reachable. Validate the server to read its storage.', 'disk' => null, 'segments' => [], 'containers' => [], 'volumes' => [], 'error' => 'The server is not reachable. Validate the server to read its storage.'], 400);
        }

        try {
            return response()->json([...ServerStorage::for($server)->snapshot(), 'error' => null]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }
}
