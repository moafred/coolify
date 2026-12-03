<?php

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

uses(RefreshDatabase::class);

beforeEach(function () {
    Server::flushIdentityMap();
    config([
        'cache.default' => 'array',
        'session.driver' => 'array',
        'queue.default' => 'sync',
        'app.maintenance.store' => 'array',
        'constants.ssh.mux_enabled' => false,
    ]);
    $settings = new InstanceSettings(['is_mcp_server_enabled' => true]);
    $settings->id = 0;
    $settings->save();

    $this->team = Team::factory()->create();
    $this->user = User::factory()->create();
    $this->team->members()->attach($this->user->id, ['role' => 'owner']);
    session(['currentTeam' => $this->team]);

    $server = Server::factory()->create([
        'team_id' => $this->team->id,
        'private_key_id' => PrivateKey::factory()->create(['team_id' => $this->team->id])->id,
    ]);
    $server->settings->update(['is_reachable' => true, 'is_usable' => true, 'force_disabled' => false]);
    $destination = StandaloneDocker::query()->where('server_id', $server->id)->firstOrFail();

    $this->application = Application::factory()->create([
        'environment_id' => Project::factory()->create(['team_id' => $this->team->id])->environments()->first()->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'build_pack' => 'dockercompose',
        'status' => 'running:healthy',
    ]);
});

/**
 * Fake one server whose `docker logs` output names the container it was asked for.
 *
 * @param  list<array{ID: string, Names: string, Labels: string}>  $containers
 */
function fakeApplicationContainers(array $containers): void
{
    Process::fake(function ($process) use ($containers) {
        $script = remoteProcessScript($process);

        return match (true) {
            str_contains($script, 'docker ps') => Process::result(output: collect($containers)
                ->map(fn (array $container) => json_encode([...$container, 'State' => 'running']))
                ->implode("\n")),
            str_contains($script, 'docker inspect') => Process::result(output: json_encode(['State' => ['Status' => 'running']])),
            str_contains($script, 'docker logs') => Process::result(output: 'logs of '.collect($containers)
                ->first(fn (array $container) => str_contains($script, $container['ID']))['Names']),
            default => Process::result(output: ''),
        };
    });
}

/**
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function callGetApplicationLogs(array $arguments = []): array
{
    auth()->forgetGuards();
    $token = test()->user->createToken('mcp-get-logs', ['read', 'read:sensitive'])->plainTextToken;

    return test()->withToken($token)->withHeaders(['Accept' => 'application/json, text/event-stream'])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'get_logs', 'arguments' => ['resource' => 'application', 'uuid' => test()->application->uuid, ...$arguments]],
    ])->assertOk()->json();
}

/**
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function getApplicationLogs(array $arguments = []): array
{
    return json_decode(callGetApplicationLogs($arguments)['result']['content'][0]['text'], true)['data'];
}

function composeContainers(): array
{
    $uuid = test()->application->uuid;

    return [
        ['ID' => 'aaa111', 'Names' => "nginx-{$uuid}-120000", 'Labels' => "coolify.applicationId=1,com.docker.compose.service=nginx,coolify.name=nginx-{$uuid}-120000"],
        ['ID' => 'bbb222', 'Names' => "php-{$uuid}-120000", 'Labels' => "com.docker.compose.service=php,coolify.applicationId=1,coolify.name=php-{$uuid}-120000"],
    ];
}

it('returns the logs of the only container of an application', function () {
    fakeApplicationContainers([['ID' => 'ccc333', 'Names' => test()->application->uuid, 'Labels' => 'coolify.applicationId=1']]);

    expect(getApplicationLogs()['logs'])->toBe('logs of '.test()->application->uuid);
});

it('keeps the first container when the application has no Docker Compose services', function () {
    $uuid = test()->application->uuid;
    fakeApplicationContainers([
        ['ID' => 'ddd444', 'Names' => "{$uuid}-120000", 'Labels' => 'coolify.applicationId=1'],
        ['ID' => 'eee555', 'Names' => "{$uuid}-130000", 'Labels' => 'coolify.applicationId=1'],
    ]);

    expect(getApplicationLogs()['logs'])->toBe("logs of {$uuid}-120000");
});

it('lists the services of a Docker Compose application instead of picking one', function () {
    fakeApplicationContainers(composeContainers());

    $data = getApplicationLogs();

    expect($data['ok'])->toBeFalse()
        ->and($data['reason'])->toBe('multiple_containers')
        ->and(array_column($data['choices'], 'service_name'))->toBe(['nginx', 'php']);
});

it('returns the logs of the container of the requested compose service', function () {
    fakeApplicationContainers(composeContainers());
    $uuid = test()->application->uuid;

    expect(getApplicationLogs(['service_name' => 'php'])['logs'])->toBe("logs of php-{$uuid}-120000")
        ->and(getApplicationLogs(['service_name' => 'nginx'])['logs'])->toBe("logs of nginx-{$uuid}-120000");
});

it('names the available services when the requested one does not exist', function () {
    fakeApplicationContainers(composeContainers());

    $data = getApplicationLogs(['service_name' => 'worker']);

    expect($data['reason'])->toBe('log_fetch_failed')
        ->and($data['message'])->toContain("No container found for service_name 'worker'. Available: nginx, php");
});

it('rejects a service_name that is not a service name', function () {
    fakeApplicationContainers(composeContainers());

    $response = callGetApplicationLogs(['service_name' => 'php; id']);

    expect(json_encode($response))->toContain('service_name must be a Docker Compose service name.');
    Process::assertNotRan(fn ($process) => str_contains(remoteProcessScript($process), 'docker logs'));
});
