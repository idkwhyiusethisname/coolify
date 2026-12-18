<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(false)]
#[IsDestructive]
class ManageServerProcesses extends RestActionTool
{
    protected string $name = 'manage_server_processes';

    protected string $description = 'See which containers and host processes use the CPU and memory of a server, linked to the Coolify resource that runs each one, see how much disk each container and volume uses, investigate one, and start, stop, restart, or kill containers or terminate host processes. Requires read ability for storage, read:sensitive ability for list and investigate (command lines and logs can hold secrets), write ability for the actions. Same validation and permissions as the REST API.';

    protected function actions(): array
    {
        return [
            'storage' => ['method' => 'GET', 'path' => 'servers/{uuid}/storage', 'ability' => 'read', 'description' => 'disk use by kind (containers, volumes, images, build cache, Coolify data, free) and the size of every container and volume, with their resources'],
            'list' => ['method' => 'GET', 'path' => 'servers/{uuid}/processes', 'ability' => 'read:sensitive', 'description' => 'server CPU and memory, every container, and the busiest host processes, with their resources'],
            'investigate_container' => ['method' => 'GET', 'path' => 'servers/{uuid}/processes/containers/{container_id}', 'ability' => 'read:sensitive', 'description' => 'details, processes, and last log lines of a container'],
            'container_action' => ['method' => 'POST', 'path' => 'servers/{uuid}/processes/containers/{container_id}', 'ability' => 'write', 'confirm' => true, 'description' => 'start, stop, restart, or kill a container (data: action)'],
            'investigate_process' => ['method' => 'GET', 'path' => 'servers/{uuid}/processes/{pid}', 'ability' => 'read:sensitive', 'description' => 'details and children of a host process'],
            'signal_process' => ['method' => 'POST', 'path' => 'servers/{uuid}/processes/{pid}/signal', 'ability' => 'write', 'confirm' => true, 'description' => 'terminate (TERM) or kill (KILL) a host process (data: signal, started_at from list)'],
        ];
    }

    protected function pathParams(): array
    {
        return [
            'uuid' => 'Server UUID.',
            'container_id' => 'Container ID from list (investigate_container, container_action).',
            'pid' => 'Process ID from list (investigate_process, signal_process).',
        ];
    }

    protected function dataDescription(): string
    {
        return 'Request body, same fields as the REST API: action (container_action: start, stop, restart, kill), signal (signal_process: TERM or KILL, default TERM), started_at (signal_process, required: the started_at of the process in list; the signal is refused when the PID now belongs to another process).';
    }
}
