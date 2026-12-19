<?php

use App\Livewire\Server\Processes;
use App\Services\ServerProcesses;
use App\Models\Application;
use App\Models\EnvironmentVariable;
use App\Models\InstanceSettings;
use App\Models\IntegrationToken;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

const PROCESSES_APP_CONTAINER = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const PROCESSES_OTHER_CONTAINER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
const PROCESSES_MARKER = '@@coolify-processes:';

beforeEach(function () {
    Server::flushIdentityMap();
    $this->withoutVite();
    config(['constants.ssh.mux_enabled' => false]);
    InstanceSettings::unguarded(fn () => InstanceSettings::updateOrCreate(['id' => 0], ['is_api_enabled' => true]));

    $this->team = Team::factory()->create();
    $this->user = User::factory()->create();
    $this->team->members()->attach($this->user->id, ['role' => 'owner']);
    $this->actingAs($this->user);
    session(['currentTeam' => $this->team]);

    $privateKey = PrivateKey::factory()->create(['team_id' => $this->team->id]);
    $this->server = Server::factory()->create(['team_id' => $this->team->id, 'private_key_id' => $privateKey->id]);
    $this->server->settings->update(['is_reachable' => true, 'is_usable' => true]);

    $destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::firstOrCreate(
        ['server_id' => $this->server->id, 'network' => 'coolify'],
        ['uuid' => (string) Str::uuid(), 'name' => 'processes-docker']
    ));
    $project = Project::factory()->create(['team_id' => $this->team->id, 'name' => 'Shop']);
    // A new project creates its production environment.
    $environment = $project->environments()->where('name', 'production')->firstOrFail();
    $this->application = Application::factory()->create([
        'uuid' => 'webappuuid0000000000000001',
        'name' => 'storefront',
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
    ]);
});

afterEach(function () {
    Server::flushIdentityMap();
});

/**
 * The output of the snapshot script: a 4-core server with 8 GiB, an application container that
 * uses 200% CPU (2 of 4 cores) and 1 GiB, a stopped container, and two host processes, one of
 * them inside the application container.
 */
function processesSnapshotOutput(): string
{
    $marker = fn (string $name) => PROCESSES_MARKER.$name;

    return implode("\n", [
        $marker('host'),
        '4',
        '8388608',  // MemTotal kB: 8 GiB
        '6291456',  // MemAvailable kB: 6 GiB, so 2 GiB used
        '0.50 0.40 0.30 2/300 1234',
        'cpu  100 0 100 700 100 0 0 0 0 0',
        'cpu  200 0 200 1200 200 0 0 0 0 0',
        $marker('containers'),
        json_encode([
            'ID' => PROCESSES_APP_CONTAINER, 'Names' => 'webappuuid0000000000000001-123456', 'Image' => 'storefront:latest',
            'State' => 'running', 'Status' => 'Up 2 hours',
            'Labels' => 'coolify.managed=true,coolify.type=application,coolify.applicationUuid=webappuuid0000000000000001,coolify.pullRequestId=0',
        ]),
        json_encode([
            'ID' => PROCESSES_OTHER_CONTAINER, 'Names' => 'leftover', 'Image' => 'busybox', 'State' => 'exited', 'Status' => 'Exited (0) 3 days ago', 'Labels' => '',
        ]),
        $marker('stats'),
        json_encode(['ID' => substr(PROCESSES_APP_CONTAINER, 0, 12), 'CPUPerc' => '200.00%', 'MemUsage' => '1GiB / 7.5GiB', 'MemPerc' => '13.33%']),
        $marker('processes'),
        '  4321     1 www-data                     80.0  12.5 1048576   7200 Thu Dec 17 08:00:00 2026 node server.js --port 3000',
        '   812     1 root                          4.0   0.5   40960  86400 Wed Dec 16 10:00:00 2026 /usr/bin/dockerd -H fd://',
        $marker('cgroups'),
        '/proc/4321/cgroup:docker-'.PROCESSES_APP_CONTAINER,
        '',
    ]);
}

function processesContainerListOutput(): string
{
    $lines = explode("\n", processesSnapshotOutput());
    $start = array_search(PROCESSES_MARKER.'containers', $lines, true);

    return implode("\n", array_slice($lines, $start + 1, 2));
}

function fakeServerProcesses(array $extra = []): void
{
    fakeRemoteProcesses([
        ...$extra,
        '*docker stats*' => Process::result(output: processesSnapshotOutput()),
        '*docker logs*' => Process::result(output: implode("\n", [
            PROCESSES_MARKER.'inspect',
            json_encode([
                'Id' => PROCESSES_APP_CONTAINER,
                'RestartCount' => 2,
                'State' => ['StartedAt' => '2026-12-17T08:00:00Z', 'ExitCode' => 0, 'OOMKilled' => false, 'Health' => ['Status' => 'healthy']],
                'HostConfig' => ['Memory' => 2147483648, 'NanoCpus' => 1500000000, 'RestartPolicy' => ['Name' => 'unless-stopped']],
                'NetworkSettings' => ['Ports' => ['3000/tcp' => null], 'Networks' => ['coolify' => []]],
            ]),
            PROCESSES_MARKER.'top',
            'PID USER %CPU %MEM RSS ELAPSED COMMAND',
            '4321 www-data 80.0 12.5 1048576 7200 node server.js --port 3000',
            PROCESSES_MARKER.'logs',
            '2026-12-17T10:00:00Z listening on 3000',
            '2026-12-17T10:00:01Z connected with DATABASE_PASSWORD=s3cret-db-password',
        ])),
        '*ps -o pid=*' => Process::result(output: implode("\n", [
            PROCESSES_MARKER.'ps',
            ' 4321     1 www-data  80.0 12.5 1048576 7200 Thu Dec 17 08:00:00 2026 node server.js --port 3000',
            PROCESSES_MARKER.'status',
            "Name:\tnode",
            "State:\tS (sleeping)",
            "PPid:\t1",
            "Threads:\t11",
            "VmPeak:\t 2097152 kB",
            PROCESSES_MARKER.'exe',
            '/usr/local/bin/node',
            PROCESSES_MARKER.'cwd',
            '/app',
            PROCESSES_MARKER.'fds',
            "0\n1\n2\n3",
            PROCESSES_MARKER.'cgroup',
            '0::/system.slice/docker-'.PROCESSES_APP_CONTAINER.'.scope',
            PROCESSES_MARKER.'children',
            ' 4400  4321 www-data   1.0  0.1  2048   60 Thu Dec 17 09:59:00 2026 node worker.js',
        ])),
        '*docker ps -a*' => Process::result(output: processesContainerListOutput()),
        // The server prints this only when the start time matched and `kill` succeeded.
        '*kill -s*' => Process::result(output: '@@coolify-signal-sent'),
        '*' => Process::result(output: ''),
    ]);
}

function processesApiToken(User $user, Team $team, array $abilities): array
{
    $plainTextToken = Str::random(40);
    $token = $user->tokens()->create([
        'name' => 'processes-api-test-'.Str::random(6),
        'token' => hash('sha256', $plainTextToken),
        'abilities' => $abilities,
        'team_id' => $team->id,
    ]);

    return ['Authorization' => 'Bearer '.$token->getKey().'|'.$plainTextToken, 'Content-Type' => 'application/json'];
}

it('renders the processes page for an owner', function () {
    fakeServerProcesses();

    $this->get(route('server.processes', ['server_uuid' => $this->server->uuid]))->assertOk();
});

it('does not open the processes page for a read-only member', function () {
    $member = User::factory()->create();
    $this->team->members()->attach($member->id, ['role' => 'member']);
    $this->actingAs($member);

    $response = $this->get(route('server.processes', ['server_uuid' => $this->server->uuid]));

    expect($response->status())->toBeIn([302, 403]);
    if ($response->isRedirect()) {
        expect($response->headers->get('Location'))->not->toContain('/processes');
    }
    Process::assertNothingRan();
});

it('shows server usage, containers with their resource, and host processes inside containers', function () {
    fakeServerProcesses();

    $component = Livewire::test(Processes::class, ['server_uuid' => $this->server->uuid])->call('load');

    expect($component->get('host'))->toMatchArray([
        'cpu_count' => 4,
        'memory_total_bytes' => 8 * 1024 ** 3,
        'memory_used_bytes' => 2 * 1024 ** 3,
        'memory_percent' => 25.0,
        'load' => [0.5, 0.4, 0.3],
        // 800 ticks passed, 600 of them idle or iowait
        'cpu_percent' => 25.0,
    ]);

    $app = collect($component->get('containers'))->firstWhere('id', PROCESSES_APP_CONTAINER);
    expect($app)->toMatchArray([
        'name' => 'webappuuid0000000000000001-123456',
        'state' => 'running',
        'cpu_percent' => 200.0,
        'cpu_percent_of_host' => 50.0,
        'memory_bytes' => 1024 ** 3,
        'memory_percent_of_host' => 12.5,
        'instance' => false,
    ])->and($app['resource'])->toMatchArray([
        'type' => 'application',
        'name' => 'storefront',
        'uuid' => 'webappuuid0000000000000001',
        'project' => 'Shop',
        'environment' => 'production',
        'link' => $this->application->fresh()->link(),
    ]);

    $stopped = collect($component->get('containers'))->firstWhere('id', PROCESSES_OTHER_CONTAINER);
    expect($stopped)->toMatchArray(['state' => 'exited', 'cpu_percent' => 0.0, 'memory_bytes' => 0, 'resource' => null]);

    $node = collect($component->get('processes'))->firstWhere('pid', 4321);
    expect($node)->toMatchArray([
        'user' => 'www-data',
        'name' => 'node',
        'command' => 'node server.js --port 3000',
        'cpu_percent' => 20.0,
        'memory_bytes' => 1024 ** 3,
        'elapsed_seconds' => 7200,
        'container_id' => PROCESSES_APP_CONTAINER,
    ])->and($node['resource']['name'])->toBe('storefront');

    $dockerd = collect($component->get('processes'))->firstWhere('pid', 812);
    expect($dockerd['container_id'])->toBeNull()->and($dockerd['resource'])->toBeNull();

    $component->assertSee('storefront')->assertDontSee('leftover');
    $component->set('showStopped', true)->assertSee('leftover');
});

it('stops a container on the server', function () {
    fakeServerProcesses();

    Livewire::test(Processes::class, ['server_uuid' => $this->server->uuid])
        ->call('load')
        ->call('containerAction', PROCESSES_APP_CONTAINER, 'stop')
        ->assertDispatched('success');

    Process::assertRan(fn ($process) => str_contains(remoteProcessScript($process), "docker stop '".PROCESSES_APP_CONTAINER."'"));
});

it('refuses an unknown container action', function () {
    fakeServerProcesses();

    Livewire::test(Processes::class, ['server_uuid' => $this->server->uuid])
        ->call('load')
        ->call('containerAction', PROCESSES_APP_CONTAINER, 'rm')
        ->assertDispatched('error');

    Process::assertNotRan(fn ($process) => str_contains(remoteProcessScript($process), 'docker rm'));
});

it('sends the chosen signal to a host process', function (string $signal) {
    fakeServerProcesses();

    Livewire::test(Processes::class, ['server_uuid' => $this->server->uuid])
        ->call('load')
        ->call('signalProcess', 812, $signal)
        ->assertDispatched('success');

    Process::assertRan(fn ($process) => str_contains(remoteProcessScript($process), "[ \"$(LC_ALL=C ps -o lstart= -p 812 | tr -s ' ' | sed 's/^ //')\" = 'Wed Dec 16 10:00:00 2026' ] && kill -s {$signal} 812 && echo @@coolify-signal-sent || true"));
})->with(['TERM', 'KILL']);

it('does not signal a process whose PID now belongs to another process', function () {
    // The start time check fails on the server, so it prints no confirmation.
    fakeServerProcesses(['*kill -s*' => Process::result(output: '')]);

    $this->postJson("/api/v1/servers/{$this->server->uuid}/processes/812/signal", ['signal' => 'KILL', 'started_at' => 'Wed Dec 16 10:00:00 2026'], processesApiToken($this->user, $this->team, ['write']))
        ->assertStatus(400)
        ->assertJsonPath('message', fn (string $message) => str_contains($message, 'was not signaled'));
});

it('requires a valid start time and PID to signal a process through the API', function (string $pid, array $body, string $field) {
    fakeServerProcesses();

    $this->postJson("/api/v1/servers/{$this->server->uuid}/processes/{$pid}/signal", $body, processesApiToken($this->user, $this->team, ['write']))
        ->assertStatus(422)
        ->assertJsonValidationErrors($field);

    Process::assertNotRan(fn ($process) => str_contains(remoteProcessScript($process), 'kill -s'));
})->with([
    'no start time' => ['812', ['signal' => 'TERM'], 'started_at'],
    'start time with shell text' => ['812', ['started_at' => "Wed Dec 16 10:00:00 2026' ; reboot '"], 'started_at'],
    'PID above the Linux maximum' => ['4194305', ['started_at' => 'Wed Dec 16 10:00:00 2026'], 'pid'],
    'PID larger than an integer' => ['99999999999999999999', ['started_at' => 'Wed Dec 16 10:00:00 2026'], 'pid'],
]);

it('refuses process requests without a token', function () {
    fakeServerProcesses();
    auth()->guard('web')->logout();

    $this->getJson("/api/v1/servers/{$this->server->uuid}/processes")->assertUnauthorized();
    $this->postJson("/api/v1/servers/{$this->server->uuid}/processes/812/signal", ['started_at' => 'Wed Dec 16 10:00:00 2026'])->assertUnauthorized();

    Process::assertNothingRan();
});

it('reports a failed read of the server instead of an empty list', function () {
    fakeRemoteProcesses(['*' => Process::result(output: '', errorOutput: 'Connection refused', exitCode: 255)]);

    $this->getJson("/api/v1/servers/{$this->server->uuid}/processes", processesApiToken($this->user, $this->team, ['read:sensitive']))
        ->assertStatus(400)
        ->assertJsonPath('message', 'Could not read the processes of this server. Check that it is reachable and try again.');
});

it('leaves out a container whose ID is not a Docker ID', function () {
    $lines = explode("\n", processesSnapshotOutput());
    $at = array_search(PROCESSES_MARKER.'stats', $lines, true);
    array_splice($lines, $at, 0, [json_encode(['ID' => "x');alert(1);//", 'Names' => 'odd', 'Image' => 'busybox', 'State' => 'running', 'Status' => 'Up', 'Labels' => ''])]);
    fakeServerProcesses(['*docker stats*' => Process::result(output: implode("\n", $lines))]);

    $component = Livewire::test(Processes::class, ['server_uuid' => $this->server->uuid])->call('load');

    expect(collect($component->get('containers'))->pluck('id')->all())->toBe([PROCESSES_APP_CONTAINER, PROCESSES_OTHER_CONTAINER]);
});

it('refuses a container ID prefix that matches more than one container', function () {
    $twin = str_repeat('a', 12).str_repeat('c', 52);
    $lines = explode("\n", processesContainerListOutput());
    $lines[] = json_encode(['ID' => $twin, 'Names' => 'twin', 'Image' => 'busybox', 'State' => 'running', 'Status' => 'Up', 'Labels' => '']);
    fakeServerProcesses(['*docker ps -a*' => Process::result(output: implode("\n", $lines))]);

    $this->postJson("/api/v1/servers/{$this->server->uuid}/processes/containers/aaaaaaaaaaaa", ['action' => 'kill'], processesApiToken($this->user, $this->team, ['write']))
        ->assertStatus(422);

    Process::assertNotRan(fn ($process) => str_contains(remoteProcessScript($process), 'docker kill'));
});

it('refuses to signal process 1 through the API', function () {
    fakeServerProcesses();

    $this->postJson("/api/v1/servers/{$this->server->uuid}/processes/1/signal", ['signal' => 'KILL', 'started_at' => 'Wed Dec 16 10:00:00 2026'], processesApiToken($this->user, $this->team, ['write']))
        ->assertStatus(400);

    Process::assertNotRan(fn ($process) => str_contains(remoteProcessScript($process), 'kill -s'));
});

it('runs kill through sudo for a non-root SSH user', function () {
    $this->server->update(['user' => 'deploy']);
    Server::flushIdentityMap();
    fakeServerProcesses();

    $this->postJson("/api/v1/servers/{$this->server->uuid}/processes/812/signal", ['signal' => 'TERM', 'started_at' => 'Wed Dec 16 10:00:00 2026'], processesApiToken($this->user, $this->team, ['write']))
        ->assertOk();

    // The check and kill run together as root, so no other process can take the PID in between.
    Process::assertRan(fn ($process) => str_contains(remoteProcessScript($process), "sudo bash -c '[ \"$(LC_ALL=C ps -o lstart= -p 812 | tr -s '\\'' '\\'' | sed '\\''s/^ //'\\'')\" = '\\''Wed Dec 16 10:00:00 2026'\\'' ] && kill -s TERM 812 && echo @@coolify-signal-sent || true'"));
});

it('investigates a container with its limits, processes, and logs', function () {
    // A locked variable of the application: its value must not show in the logs.
    EnvironmentVariable::create([
        'key' => 'DATABASE_PASSWORD',
        'value' => 's3cret-db-password',
        'is_shown_once' => true,
        'resourceable_type' => Application::class,
        'resourceable_id' => $this->application->id,
    ]);
    fakeServerProcesses();

    $component = Livewire::test(Processes::class, ['server_uuid' => $this->server->uuid])
        ->call('load')
        ->call('investigateContainer', PROCESSES_APP_CONTAINER);

    expect($component->get('investigation'))->toMatchArray([
        'kind' => 'container',
        'restart_count' => 2,
        'health' => 'healthy',
        'memory_limit_configured_bytes' => 2147483648,
        'cpu_limit' => 1.5,
        'restart_policy' => 'unless-stopped',
    ])->and($component->get('investigation.processes.0.pid'))->toBe(4321)
        ->and($component->get('investigation.logs'))->toStartWith("2026-12-17T10:00:00Z listening on 3000\n2026-12-17T10:00:01Z connected with DATABASE_PASSWORD=")
        ->not->toContain('s3cret-db-password');

    $component->assertSee('listening on 3000')->assertDontSee('s3cret-db-password');
});

it('investigates a host process and finds its container and resource', function () {
    fakeServerProcesses();

    $component = Livewire::test(Processes::class, ['server_uuid' => $this->server->uuid])
        ->call('load')
        ->call('investigateProcess', 4321);

    expect($component->get('investigation'))->toMatchArray([
        'kind' => 'process',
        'pid' => 4321,
        'state' => 'S (sleeping)',
        'threads' => 11,
        'executable' => '/usr/local/bin/node',
        'working_directory' => '/app',
        'open_files' => 4,
        'container_id' => PROCESSES_APP_CONTAINER,
    ])->and($component->get('investigation.resource.name'))->toBe('storefront')
        ->and($component->get('investigation.children.0.pid'))->toBe(4400);
});

it('hides command lines and logs when the remote secrets of the resource cannot be fetched', function () {
    // The application reads API_KEY from a secret manager that is down, so its value cannot be redacted.
    Http::fake(['https://api.doppler.com/*' => Http::response(['messages' => ['Doppler is down']], 503)]);
    $token = IntegrationToken::query()->create([
        'team_id' => $this->team->id,
        'provider' => 'doppler',
        'name' => 'Doppler',
        'token' => 'the-secret-token',
        'capabilities' => ['secrets'],
    ]);
    $this->application->secretManagerLink()->create(['integration_token_id' => $token->id]);
    $this->application->environment_variables()->create(['key' => 'API_KEY', 'value' => '{{vault.API_KEY}}']);
    fakeServerProcesses();

    $component = Livewire::test(Processes::class, ['server_uuid' => $this->server->uuid])->call('load');

    expect(collect($component->get('processes'))->firstWhere('pid', 4321)['command'])->toBe(ServerProcesses::HIDDEN_TEXT)
        // dockerd runs outside any container, so it has no resource secrets to hide.
        ->and(collect($component->get('processes'))->firstWhere('pid', 812)['command'])->toBe('/usr/bin/dockerd -H fd://');

    $component->call('investigateContainer', PROCESSES_APP_CONTAINER);

    expect($component->get('investigation.logs'))->toBe(ServerProcesses::HIDDEN_TEXT)
        ->and($component->get('investigation.processes.0.command'))->toBe(ServerProcesses::HIDDEN_TEXT);
});

it('lists processes through the API with a read:sensitive token', function () {
    fakeServerProcesses();

    $this->getJson("/api/v1/servers/{$this->server->uuid}/processes", processesApiToken($this->user, $this->team, ['read:sensitive']))
        ->assertOk()
        ->assertJsonPath('host.cpu_count', 4)
        ->assertJsonPath('containers.0.resource.name', 'storefront')
        ->assertJsonPath('error', null);
});

it('refuses the process list to a token without read:sensitive', function () {
    fakeServerProcesses();

    $this->getJson("/api/v1/servers/{$this->server->uuid}/processes", processesApiToken($this->user, $this->team, ['read']))
        ->assertForbidden();

    Process::assertNothingRan();
});

it('does not find the server of another team through the API', function () {
    fakeServerProcesses();
    $otherTeam = Team::factory()->create();
    $otherServer = Server::factory()->create([
        'team_id' => $otherTeam->id,
        'private_key_id' => PrivateKey::factory()->create(['team_id' => $otherTeam->id])->id,
    ]);

    $this->postJson("/api/v1/servers/{$otherServer->uuid}/processes/812/signal", ['signal' => 'KILL', 'started_at' => 'Wed Dec 16 10:00:00 2026'], processesApiToken($this->user, $this->team, ['root']))
        ->assertNotFound();

    Process::assertNothingRan();
});

it('validates the container action of the API', function () {
    fakeServerProcesses();

    $this->postJson("/api/v1/servers/{$this->server->uuid}/processes/containers/".PROCESSES_APP_CONTAINER, ['action' => 'remove'], processesApiToken($this->user, $this->team, ['write']))
        ->assertStatus(422)
        ->assertJsonValidationErrors('action');

    Process::assertNothingRan();
});
