<?php

// A panel of its own for the tests, in memory of a container: the panel's code with a small SQLite file as its database. "php base.php" makes the
// file, "require 'base.php'" starts the panel on it. No other panel is touched, nothing is sent: letters go to a list, and Wings is a list of calls.
declare(strict_types=1);

const FILE = '/tmp/alone.sqlite';
$set = [
    'APP_ENV' => 'testing', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)), 'APP_URL' => 'http://panel.test', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => FILE,
    'CACHE_STORE' => 'array', 'CACHE_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'stderr', 'LOG_LEVEL' => 'error',
];
foreach ($set as $name => $value) {
    putenv("$name=$value");
    $_ENV[$name] = $_SERVER[$name] = $value;
}
$make = isset($argv[0]) && realpath($argv[0]) === __FILE__;
if ($make) {
    @unlink(FILE);
    $db = new PDO('sqlite:'.FILE);
    $sql = file_get_contents('/app/database/schema/mysql-schema.sql');
    preg_match_all('/CREATE TABLE `(\w+)` \((.*?)\n\) ENGINE/s', $sql, $tables, PREG_SET_ORDER);
    foreach ($tables as [, $table, $body]) {
        $parts = $after = [];
        foreach (explode("\n", trim($body)) as $line) {
            $line = rtrim(trim($line), ',');
            if (preg_match('/^`(\w+)` (\w+)(.*)$/', $line, $one)) {
                [, $name, $type, $rest] = $one;
                if (str_contains($rest, 'AUTO_INCREMENT')) {
                    $parts[] = "`$name` integer primary key autoincrement";

                    continue;
                }
                $kind = match (true) {
                    str_contains($type, 'int') => 'integer', in_array($type, ['decimal', 'double', 'float'], true) => 'numeric', default => 'text',
                };
                $default = preg_match("/DEFAULT ('[^']*'|NULL|CURRENT_TIMESTAMP|[\\d.]+)/i", $rest, $is) ? " default $is[1]" : '';
                $parts[] = "`$name` $kind".(str_contains($rest, 'NOT NULL') ? ' not null' : '').$default;
            } elseif (preg_match('/^UNIQUE KEY `(\w+)` \((.+)\)$/', $line, $one)) {
                $after[] = "create unique index `{$table}_$one[1]` on `$table` ($one[2])";
            } elseif (preg_match('/^PRIMARY KEY \((.+)\)$/', $line, $one) && ! str_contains(implode($parts), 'autoincrement')) {
                $parts[] = "primary key ($one[1])";
            }
        }
        $db->exec("create table `$table` (".implode(', ', $parts).')');
        array_map($db->exec(...), $after);
    }
    preg_match_all('/^INSERT INTO `migrations`.*?;$/ms', $sql, $rows);
    array_map(fn (string $one) => $db->exec(str_replace("\\'", "''", $one)), $rows[0]);
}

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if ($make) {
    Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
    Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true, '--path' => '/app/extensions/proxy/database/migrations', '--realpath' => true]);
    Illuminate\Support\Facades\DB::table('extensions')->insert(['identifier' => 'proxy', 'enabled' => true, 'version' => '1.1.0', 'created_at' => now(), 'updated_at' => now()]);
    // Our other extensions beside it, where they are asked for (tests/near.php).
    foreach (array_filter(explode(' ', (string) getenv('NEAR'))) as $id) {
        is_dir("/app/extensions/$id/database/migrations") && Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true, '--path' => "/app/extensions/$id/database/migrations", '--realpath' => true]);
        Illuminate\Support\Facades\DB::table('extensions')->insert(['identifier' => $id, 'enabled' => true, 'version' => '1.1.0', 'created_at' => now(), 'updated_at' => now()]);
    }
    // The panel brings eggs with it when it is set up. The tests make theirs from one.
    Pterodactyl\Models\Egg::query()->forceCreate(['uuid' => (string) Illuminate\Support\Str::uuid(), 'author' => 'test@panel.test', 'name' => 'Base', 'description' => '', 'docker_images' => ['One' => 'test/one:1'], 'startup' => 'run', 'features' => [], 'file_denylist' => [], 'config_stop' => 'stop', 'config_files' => '{}', 'config_logs' => '{}', 'config_startup' => '{"done":"ready"}']);
    echo "made\n";
}
