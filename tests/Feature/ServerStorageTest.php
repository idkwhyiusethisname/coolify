<?php

use App\Livewire\Server\Storage;
use App\Models\Application;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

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
        ['uuid' => (string) Str::uuid(), 'name' => 'storage-docker']
    ));
    // A new project creates its production environment.
    $environment = Project::factory()->create(['team_id' => $this->team->id, 'name' => 'Shop'])
        ->environments()->where('name', 'production')->firstOrFail();
    $this->application = Application::factory()->create([
        'uuid' => 'storageapp0000000000000001',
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
 * A 100 GiB disk with 50 GiB used. Docker reports 2 GB of container layers, 5 GB of volumes,
 * 10 GB of images, and 1 GB of build cache; /data/coolify holds 4 GB. The application container
 * wrote 1 GB and mounts a 3 GB volume; a 2 GB volume is not used by any container.
 */
function storageSnapshotOutput(): string
{
    $container = str_repeat('c', 64);

    return implode("\n", [
        '@@coolify-storage:disk-docker',
        '/dev/sda1 107374182400 53687091200 53687091200 50% /',
        '@@coolify-storage:disk-data',
        '/dev/sda1 107374182400 53687091200 53687091200 50% /',
        '@@coolify-storage:df',
        json_encode(['Type' => 'Images', 'Size' => '10GB', 'Reclaimable' => '4GB (40%)']),
        json_encode(['Type' => 'Containers', 'Size' => '2GB', 'Reclaimable' => '0B (0%)']),
        json_encode(['Type' => 'Local Volumes', 'Size' => '5GB', 'Reclaimable' => '2GB (40%)']),
        json_encode(['Type' => 'Build Cache', 'Size' => '1GB', 'Reclaimable' => '1GB']),
        '@@coolify-storage:df-verbose',
        json_encode([
            'Containers' => [['ID' => substr($container, 0, 12), 'Names' => 'storageapp0000000000000001-1', 'Size' => '1GB (virtual 3GB)']],
            'Volumes' => [
                ['Name' => 'storefront-data', 'Size' => '3GB', 'Links' => '1'],
                ['Name' => 'orphan-data', 'Size' => '2GB', 'Links' => '0'],
            ],
        ]),
        '@@coolify-storage:containers',
        json_encode([
            'ID' => $container, 'Names' => 'storageapp0000000000000001-1', 'Image' => 'storefront:latest', 'State' => 'running',
            'Mounts' => 'storefront-data,/data/coolify/applications/storageapp0000000000000001',
            'Labels' => 'coolify.managed=true,coolify.type=application,coolify.applicationUuid=storageapp0000000000000001',
        ]),
        '@@coolify-storage:data',
        '4000000000',
        '',
    ]);
}

function fakeServerStorage(): void
{
    fakeRemoteProcesses([
        '*docker system df*' => Process::result(output: storageSnapshotOutput()),
        '*' => Process::result(output: ''),
    ]);
}

function storageApiToken(User $user, Team $team, array $abilities): array
{
    $plainTextToken = Str::random(40);
    $token = $user->tokens()->create([
        'name' => 'storage-api-test-'.Str::random(6),
        'token' => hash('sha256', $plainTextToken),
        'abilities' => $abilities,
        'team_id' => $team->id,
    ]);

    return ['Authorization' => 'Bearer '.$token->getKey().'|'.$plainTextToken, 'Content-Type' => 'application/json'];
}

it('renders the storage page for an owner', function () {
    fakeServerStorage();

    $this->get(route('server.storage', ['server_uuid' => $this->server->uuid]))->assertOk();
});

it('splits the disk by kind and leaves the rest as other', function () {
    fakeServerStorage();

    $component = Livewire::test(Storage::class, ['server_uuid' => $this->server->uuid])->call('load');

    expect($component->get('disk'))->toMatchArray([
        'mount' => '/',
        'size_bytes' => 107374182400,
        'used_bytes' => 53687091200,
        'free_bytes' => 53687091200,
        'used_percent' => 50.0,
    ]);
    expect(collect($component->get('segments'))->pluck('bytes', 'key')->all())->toBe([
        'containers' => 2_000_000_000,
        'volumes' => 5_000_000_000,
        'images' => 10_000_000_000,
        'build_cache' => 1_000_000_000,
        'coolify_data' => 4_000_000_000,
        // 50 GiB used minus the 22 GB above
        'other' => 53687091200 - 22_000_000_000,
    ]);
});

it('gives each container its writable layer and volumes, linked to its resource', function () {
    fakeServerStorage();

    $component = Livewire::test(Storage::class, ['server_uuid' => $this->server->uuid])->call('load');

    expect($component->get('containers.0'))->toMatchArray([
        'name' => 'storageapp0000000000000001-1',
        'writable_bytes' => 1_000_000_000,
        'volume_bytes' => 3_000_000_000,
        'total_bytes' => 4_000_000_000,
        'volumes' => ['storefront-data'],
    ])->and($component->get('containers.0.resource.name'))->toBe('storefront');

    expect(collect($component->get('volumes'))->firstWhere('name', 'orphan-data'))
        ->toMatchArray(['bytes' => 2_000_000_000, 'containers' => []]);

    $component->assertSee('storefront')
        ->call('setView', 'volumes')
        ->assertSee('orphan-data')
        ->assertSee('Not used by any container');
});

it('does not count Coolify data on another disk', function () {
    fakeRemoteProcesses([
        '*docker system df*' => Process::result(output: str_replace(
            "disk-data\n/dev/sda1 107374182400 53687091200 53687091200 50% /",
            "disk-data\n/dev/sdb1 10737418240 5368709120 5368709120 50% /data",
            storageSnapshotOutput(),
        )),
    ]);

    $component = Livewire::test(Storage::class, ['server_uuid' => $this->server->uuid])->call('load');

    expect(collect($component->get('segments'))->firstWhere('key', 'coolify_data')['bytes'])->toBe(0);
});

it('runs the docker commands through sudo for a non-root SSH user', function () {
    $this->server->update(['user' => 'deploy']);
    Server::flushIdentityMap();
    fakeServerStorage();

    Livewire::test(Storage::class, ['server_uuid' => $this->server->uuid])->call('load');

    Process::assertRan(fn ($process) => str_contains(remoteProcessScript($process), "sudo timeout -k 5s 60s docker system df --format '{{json .}}'"));
});

it('measures the Coolify data directory by the disk space it takes', function () {
    fakeServerStorage();

    Livewire::test(Storage::class, ['server_uuid' => $this->server->uuid])->call('load');

    Process::assertRan(fn ($process) => str_contains(remoteProcessScript($process), "timeout -k 5s 60s du -sx -B1 '/data/coolify' 2>/dev/null | cut -f1 || true"));
});

it('shows a failed read of the server instead of an empty disk', function () {
    fakeServerStorage();
    $component = Livewire::test(Storage::class, ['server_uuid' => $this->server->uuid])->call('load');
    expect($component->get('containers'))->not->toBeEmpty();

    fakeRemoteProcesses(['*' => Process::result(output: '', errorOutput: 'Connection refused', exitCode: 255)]);
    $component->call('load');

    expect($component->get('error'))->toBe('Could not read the storage of this server. Check that it is reachable and try again.')
        ->and($component->get('disk'))->toBe([])
        ->and($component->get('containers'))->toBe([]);

    $this->getJson("/api/v1/servers/{$this->server->uuid}/storage", storageApiToken($this->user, $this->team, ['read']))
        ->assertStatus(400)
        ->assertJsonPath('message', 'Could not read the storage of this server. Check that it is reachable and try again.');
});

it('reports a failed container listing instead of a server without containers', function () {
    // docker ps failed, so the script printed its failure marker after the containers marker.
    $output = str_replace('@@coolify-storage:containers', "@@coolify-storage:containers\n@@coolify-storage:containers-failed", storageSnapshotOutput());
    fakeRemoteProcesses([
        '*docker system df*' => Process::result(output: $output),
        '*' => Process::result(output: ''),
    ]);

    $this->getJson("/api/v1/servers/{$this->server->uuid}/storage", storageApiToken($this->user, $this->team, ['read']))
        ->assertStatus(400)
        ->assertJsonPath('message', 'Could not list the containers of this server. Check that Docker is running and try again.');
});

it('answers 400 for a server that is not reachable', function () {
    fakeServerStorage();
    $this->server->settings->update(['is_reachable' => false]);
    Server::flushIdentityMap();

    $this->getJson("/api/v1/servers/{$this->server->uuid}/storage", storageApiToken($this->user, $this->team, ['read']))
        ->assertStatus(400)
        ->assertJsonPath('error', 'The server is not reachable. Validate the server to read its storage.');

    Process::assertNothingRan();
});

it('returns the storage through the API with a read token', function () {
    fakeServerStorage();

    $this->getJson("/api/v1/servers/{$this->server->uuid}/storage", storageApiToken($this->user, $this->team, ['read']))
        ->assertOk()
        ->assertJsonPath('disk.size_bytes', 107374182400)
        ->assertJsonPath('containers.0.resource.name', 'storefront')
        ->assertJsonPath('error', null);
});

it('does not return the storage of a server of another team', function () {
    fakeServerStorage();
    $otherTeam = Team::factory()->create();
    $otherServer = Server::factory()->create([
        'team_id' => $otherTeam->id,
        'private_key_id' => PrivateKey::factory()->create(['team_id' => $otherTeam->id])->id,
    ]);

    $this->getJson("/api/v1/servers/{$otherServer->uuid}/storage", storageApiToken($this->user, $this->team, ['root']))
        ->assertNotFound();

    Process::assertNothingRan();
});

it('does not return the storage to a read-only member', function () {
    fakeServerStorage();
    $member = User::factory()->create();
    $this->team->members()->attach($member->id, ['role' => 'member']);

    $this->getJson("/api/v1/servers/{$this->server->uuid}/storage", storageApiToken($member, $this->team, ['read']))
        ->assertForbidden();

    Process::assertNothingRan();
});
