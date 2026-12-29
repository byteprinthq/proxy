<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\ApiKey;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;

/** People, nodes and servers for a test. Made inside a transaction that is never finished. */
final class World
{
    public User $root;

    public User $owner;

    public User $friend;

    public User $helper;

    public Node $node;

    public Node $other;

    public Egg $egg;

    public Server $server;

    public Server $far;

    /** @var array<string, string|int> */
    public array $names = [];

    public function __construct(private $app, private $kernel)
    {
        $through = fn () => new class
        {
            public function handle($request, $next)
            {
                return $next($request);
            }
        };
        foreach ([ValidateCsrfToken::class, Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class, ThrottleRequests::class, ThrottleRequestsWithRedis::class] as $one) {
            $app->bind($one, $through);
        }
        // Sessions of the test live in memory, and its requests come as from a browser.
        config(['session.driver' => 'array', 'pterodactyl.auth.2fa_required' => 0, 'mail.default' => 'array']);
        foreach (['root', 'owner', 'friend', 'helper'] as $name) {
            $this->$name = $this->person($name, $name === 'root');
        }
        $location = Location::query()->forceCreate(['short' => Str::random(8), 'long' => 'Test']);
        foreach (['node', 'other'] as $name) {
            $this->$name = Node::query()->forceCreate(['uuid' => (string) Str::uuid(), 'public' => true, 'name' => "Test $name", 'location_id' => $location->id, 'fqdn' => '127.0.0.1', 'scheme' => 'http', 'memory' => 4096, 'memory_overallocate' => 0, 'disk' => 9000,
                'disk_overallocate' => 0, 'upload_size' => 100, 'daemon_token_id' => Str::random(16), 'daemon_token' => encrypt(Str::random(64)), 'daemonListen' => 1, 'daemonSFTP' => 2, 'daemonBase' => '/var/lib/test']);
        }
        $this->egg = Egg::query()->first()->replicate();
        $this->egg->forceFill(['uuid' => (string) Str::uuid(), 'name' => 'Test egg', 'docker_images' => ['One' => 'test/one:1', 'Two' => 'test/two:1'], 'startup' => 'run {{WORLD}}'])->save();
        foreach ([['WORLD', 'earth', true, true], ['SECRET', 'hush-hush', false, false]] as [$name, $value, $see, $edit]) {
            EggVariable::query()->forceCreate(['egg_id' => $this->egg->id, 'name' => $name, 'description' => '', 'env_variable' => $name, 'default_value' => $value, 'user_viewable' => $see, 'user_editable' => $edit, 'rules' => 'required|string|max:20']);
        }
        $this->server = $this->server('Near', $this->owner, $this->node);
        $this->far = $this->server('Far', $this->owner, $this->other);
        Subuser::query()->forceCreate(['user_id' => $this->friend->id, 'server_id' => $this->server->id, 'permissions' => ['websocket.connect', 'control.console', 'file.read']]);
        $free = $this->address($this->node, null);
        $backup = Backup::query()->forceCreate(['server_id' => $this->server->id, 'uuid' => (string) Str::uuid(), 'name' => 'Test', 'ignored_files' => [], 'disk' => 'wings', 'is_successful' => true, 'completed_at' => now(), 'bytes' => 1]);
        $host = DB::table('database_hosts')->insertGetId(['name' => 'Test', 'host' => '127.0.0.1', 'port' => 1, 'username' => 'x', 'password' => encrypt('host-secret'), 'max_databases' => 5]);
        $database = DB::table('databases')->insertGetId(['server_id' => $this->server->id, 'database_host_id' => $host, 'database' => 's1_test', 'username' => 'u1_test', 'remote' => '%', 'password' => encrypt('database-secret'), 'max_connections' => 0]);
        $schedule = DB::table('schedules')->insertGetId(['server_id' => $this->server->id, 'name' => 'Test', 'cron_day_of_week' => '*', 'cron_month' => '*', 'cron_day_of_month' => '*', 'cron_hour' => '*', 'cron_minute' => '*', 'is_active' => false, 'is_processing' => false]);
        $task = DB::table('tasks')->insertGetId(['schedule_id' => $schedule, 'sequence_id' => 1, 'action' => 'power', 'payload' => 'start', 'time_offset' => 0, 'is_queued' => false]);
        $mount = DB::table('mounts')->insertGetId(['uuid' => (string) Str::uuid(), 'name' => Str::random(12), 'source' => '/a', 'target' => '/b', 'read_only' => true, 'user_mountable' => false]);
        $tag = DB::table('tags')->insertGetId(['name' => 'Test', 'slug' => Str::random(12)]);
        $this->names = ['node' => $this->node->id, 'user' => $this->owner->id, 'egg' => $this->egg->id, 'variable' => $this->egg->variables()->value('id'), 'allocation' => $free->id, 'location' => $location->id, 'backup' => $backup->uuid, 'databaseHost' => $host, 'database' => $database,
            'schedule' => $schedule, 'task' => $task, 'mount' => $mount, 'tag' => $tag, 'extension' => 'staff', 'theme' => 'classic', 'job' => (string) Str::uuid(), 'identifier' => 'nothing', 'external_id' => 'nothing'];
    }

    public function person(string $name, bool $root = false): User
    {
        return User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => $name.Str::lower(Str::random(6)), 'email' => $name.Str::lower(Str::random(6)).'@example.test', 'name_first' => ucfirst($name), 'name_last' => 'Test', 'password' => 'x', 'language' => 'en', 'root_admin' => $root]);
    }

    public function address(Node $node, ?int $server): Allocation
    {
        static $port = 40000;

        return Allocation::query()->forceCreate(['node_id' => $node->id, 'ip' => '10.0.0.1', 'port' => $port++, 'server_id' => $server]);
    }

    public function server(string $name, User $owner, Node $node): Server
    {
        $address = $this->address($node, null);
        $server = Server::query()->forceCreate(['uuid' => $uuid = (string) Str::uuid(), 'status' => null, 'uuidShort' => substr($uuid, 0, 8), 'node_id' => $node->id, 'name' => $name, 'description' => '', 'owner_id' => $owner->id, 'memory' => 512, 'swap' => 0, 'disk' => 1000, 'io' => 500, 'cpu' => 100, 'oom_disabled' => false,
            'allocation_id' => $address->id, 'egg_id' => $this->egg->id, 'startup' => 'run {{WORLD}}', 'image' => 'test/one:1', 'installed_at' => now(), 'database_limit' => 3, 'allocation_limit' => 3, 'backup_limit' => 3]);
        $address->update(['server_id' => $server->id]);

        return $server;
    }

    public function key(User $user, int $type): string
    {
        $secret = Str::random(ApiKey::KEY_LENGTH);
        $id = Str::random(ApiKey::IDENTIFIER_LENGTH);
        ApiKey::query()->forceCreate(['user_id' => $user->id, 'key_type' => $type, 'identifier' => $id, 'token' => encrypt($secret), 'memo' => 'test', 'allowed_ips' => []]);

        return $id.$secret;
    }

    /** An address with the test's own things in place of its names. */
    public function fill(string $uri): string
    {
        return preg_replace_callback('/\{(\w+)\??(?::\w+)?\}/', function (array $found) use ($uri): string {
            $name = $found[1];
            if ($name === 'server') {
                return str_contains($uri, 'api/admin') ? (string) $this->server->id : $this->server->uuid;
            }
            if ($name === 'user' && str_contains($uri, 'api/client')) {
                return $this->friend->uuid;
            }
            if ($name === 'allocation' && str_contains($uri, 'api/client')) {
                return (string) $this->server->allocation_id;
            }
            if ($name === 'database') {
                return Pterodactyl\Facades\Hashids::encode($this->names['database']);
            }

            return (string) ($this->names[$name] ?? 1);
        }, $uri);
    }

    /** @var array<string, mixed>|null */
    private static ?array $binders = null;

    /** @param array<string, mixed> $body */
    public function ask(?User $user, string $method, string $path, array $body = [], ?string $key = null, array $session = []): Symfony\Component\HttpFoundation\Response
    {
        $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_HOST' => parse_url(config('app.url'), PHP_URL_HOST), 'HTTP_REFERER' => config('app.url').'/', 'HTTP_ORIGIN' => config('app.url')];
        if ($key !== null) {
            $server['HTTP_AUTHORIZATION'] = "Bearer $key";
            unset($server['HTTP_REFERER'], $server['HTTP_ORIGIN']);
        }
        $request = Request::create($path, $method, $method === 'GET' ? $body : [], [], [], $server, $method === 'GET' ? null : json_encode((object) $body));
        // The panel's client routes teach the router to read {user} and {server} differently. One process per request forgets that, this one must too.
        $router = $this->app['router'];
        self::$binders ??= (fn (): array => $this->binders)->call($router);
        (function (array $binders): void { $this->binders = $binders; })->call($router, self::$binders);
        $this->app->instance('request', $request);
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();
        $store = $this->app['session']->driver();
        $store->flush();
        if ($user !== null) {
            // Signed in the way a browser is: the session names the person, and the panel finds them.
            $store->put($this->app['auth']->guard('web')->getName(), $user->id);
            foreach ($session as $name => $value) {
                $store->put($name, $value);
            }
            $store->save();
            $request->cookies->set(config('session.cookie'), encrypt(Illuminate\Cookie\CookieValuePrefix::create(config('session.cookie'), app('encrypter')->getKey()).$store->getId(), false));
            $this->app['auth']->forgetGuards();
        }

        return $this->kernel->handle($request);
    }
}
