<?php

// Nunca usa la base de la aplicación: crea y elimina una base y usuario temporales.
use App\Models\Person;
use App\Models\Resource as DistributionResource;
use App\Models\Sector;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
$host = getenv('HU07_TEST_DB_HOST') ?: '127.0.0.1';
$port = getenv('HU07_TEST_DB_PORT') ?: '3308';
if (! in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
    throw new RuntimeException('Esta comprobación solo admite un servidor local.');
}
$admin = new PDO('mysql:host='.$host.';port='.$port.';charset=utf8mb4',
    getenv('HU07_TEST_ADMIN_USER') ?: 'root', getenv('HU07_TEST_ADMIN_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]);
$version = (string) $admin->query('SELECT VERSION()')->fetchColumn();
if (! str_contains($version, 'MariaDB')) {
    throw new RuntimeException('La comprobación requiere MariaDB, motor del proyecto.');
}
$suffix = gmdate('YmdHis').'_'.bin2hex(random_bytes(3));
$database = 'coquechas_hu07_test_'.$suffix;
$username = 'hu07_'.bin2hex(random_bytes(4));
$password = bin2hex(random_bytes(20));
if (! preg_match('/^coquechas_hu07_test_[a-z0-9_]+$/', $database)) {
    throw new RuntimeException('Nombre temporal inválido.');
}
$work = rtrim(getenv('HU07_TEST_WORK_DIR') ?: sys_get_temp_dir(), '/\\').'/hu07_'.$suffix;
if (! mkdir($work, 0777, true) && ! is_dir($work)) {
    throw new RuntimeException('No se pudo crear el directorio temporal.');
}
$createdDatabase = false;
$createdUser = false;
$processes = [];
$caseDirectories = [];
$evidence = ['engine' => $version, 'temporary_database' => $database, 'isolation' => 'REPEATABLE-READ', 'cases' => []];
$failure = null;
try {
    $admin->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $createdDatabase = true;
    $admin->exec('CREATE USER '.$admin->quote($username)."@'127.0.0.1' IDENTIFIED BY ".$admin->quote($password));
    $createdUser = true;
    $admin->exec('GRANT ALL PRIVILEGES ON `'.$database.'`.* TO '.$admin->quote($username)."@'127.0.0.1'");
    $env = [
        'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
        'APP_CONFIG_CACHE' => $work.'/no-cached-config.php', 'DB_CONNECTION' => 'mysql', 'DB_URL' => '',
        'DB_HOST' => $host, 'DB_PORT' => (string) $port, 'DB_DATABASE' => $database,
        'DB_USERNAME' => $username, 'DB_PASSWORD' => $password,
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
    ];
    foreach ($env as $key => $value) {
        putenv($key.'='.$value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    if (DB::connection()->getDatabaseName() !== $database || DB::connection()->getDriverName() !== 'mysql') {
        throw new RuntimeException('No se seleccionó la base temporal; se cancela antes de migrar.');
    }
    if (Artisan::call('migrate', ['--force' => true]) !== 0) {
        throw new RuntimeException('Falló la migración de la base temporal: '.Artisan::output());
    }
    DB::statement("SET time_zone = '+00:00'");
    $scenarios = [
        ['name' => 'create-create', 'modes' => ['create', 'create'], 'resources' => 1],
        ['name' => 'update-create', 'modes' => ['update', 'create'], 'resources' => 1],
        ['name' => 'create-create-reversed-resources', 'modes' => ['create', 'create'], 'resources' => 2],
        ['name' => 'update-update', 'modes' => ['update', 'update'], 'resources' => 1],
    ];
    foreach ($scenarios as $index => $scenario) {
        $dir = $work.'/case-'.$index;
        mkdir($dir);
        $caseDirectories[] = $dir;
        $sectors = [];
        $workers = [];
        foreach (['a', 'b'] as $label) {
            $sectors[$label] = Sector::create(['name' => 'HU07 '.$index.' '.$label, 'status' => 'active']);
        }
        $resources = [];
        for ($resourceIndex = 0; $resourceIndex < $scenario['resources']; $resourceIndex++) {
            $resource = DistributionResource::create(['name' => 'Compartido '.$index.' '.$resourceIndex, 'resource_type' => 'pump', 'status' => 'available']);
            $resource->sectors()->attach([$sectors['a']->id, $sectors['b']->id]);
            $resources[] = $resource->id;
        }
        $beforeLogs = DB::table('resource_conflict_logs')->count();
        $beforeNotices = DB::table('notifications')->count();
        foreach (['a', 'b'] as $workerIndex => $label) {
            $actor = Person::create(['first_name' => 'Actor', 'last_name' => $index.$label, 'document_number' => 'ACT-'.$index.$label, 'status' => 'active']);
            $person = Person::create(['first_name' => 'Responsable', 'last_name' => $index.$label, 'document_number' => 'RESP-'.$index.$label, 'status' => 'active']);
            $person->sectorAssignments()->create(['sector_id' => $sectors[$label]->id, 'starts_on' => '2026-01-01']);
            $user = User::factory()->create(['email' => 'hu07-'.$index.$label.'@example.test']);
            $mode = $scenario['modes'][$workerIndex];
            $old = null;
            if ($mode === 'update') {
                $old = Shift::create(['sector_id' => $sectors[$label]->id, 'responsible_id' => $person->id, 'created_by' => $actor->id,
                    'starts_at' => '2026-11-18 '.($workerIndex === 0 ? '10:00:00' : '11:00:00'),
                    'ends_at' => '2026-11-18 '.($workerIndex === 0 ? '11:00:00' : '12:00:00'), 'status' => 'planned']);
                $old->resources()->attach($resources);
            }
            $ids = $label === 'b' ? array_reverse($resources) : $resources;
            $fixture = ['mode' => $mode, 'shift_id' => $old?->id, 'user_id' => $user->id, 'actor_id' => $actor->id, 'resource_ids' => $ids,
                'data' => ['sector_id' => $sectors[$label]->id, 'responsible_id' => $person->id,
                    'starts_at' => '2026-11-18 14:00:00', 'ends_at' => '2026-11-18 15:00:00', 'status' => 'planned']];
            file_put_contents($dir.'/fixture-'.$label.'.json', json_encode($fixture, JSON_THROW_ON_ERROR));
            $process = new Process([PHP_BINARY, $root.'/tests/Support/hu07-concurrency-worker.php', $dir.'/fixture-'.$label.'.json', $dir, $label], $root, $env, null, 60);
            $workers[$label] = $process;
            $processes[] = $process;
        }
        foreach ($workers as $process) {
            $process->start();
        }
        $deadline = microtime(true) + 25;
        while (! is_file($dir.'/ready-a.json') || ! is_file($dir.'/ready-b.json')) {
            foreach ($workers as $label => $process) {
                if (! $process->isRunning()) {
                    throw new RuntimeException('Worker '.$label.' terminó antes de la barrera: '.$process->getOutput().' '.$process->getErrorOutput());
                }
            }
            if (microtime(true) > $deadline) {
                throw new RuntimeException('No se alcanzó la barrera para ambos procesos.');
            }
            usleep(10000);
        }
        file_put_contents($dir.'/go', 'go');
        $results = [];
        foreach ($workers as $label => $process) {
            $process->wait();
            if (! $process->isSuccessful()) {
                throw new RuntimeException('Falló worker '.$label.': '.$process->getOutput().' '.$process->getErrorOutput());
            }
            $results[$label] = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        }
        $successes = array_filter($results, static fn (array $result): bool => in_array($result['status'], [200, 201], true));
        $conflicts = array_filter($results, static fn (array $result): bool => $result['status'] === 409 && ($result['type'] ?? '') === 'resource_conflict');
        if (count($successes) !== 1 || count($conflicts) !== 1) {
            throw new RuntimeException('Se esperaba una reserva aceptada y un conflicto: '.json_encode($results));
        }
        $loser = array_key_first($conflicts);
        $loserFixture = json_decode(file_get_contents($dir.'/fixture-'.$loser.'.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($resources as $id) {
            $count = DB::table('shift_resources as allocation')->join('shifts', 'shifts.id', '=', 'allocation.shift_id')
                ->where('allocation.resource_id', $id)->whereIn('shifts.status', Shift::RESERVING_STATUSES)
                ->where('shifts.starts_at', '<', '2026-11-18 15:00:00')->where('shifts.ends_at', '>', '2026-11-18 14:00:00')->count();
            if ($count !== 1) {
                throw new RuntimeException('Se detectó doble reserva o reserva faltante en el recurso '.$id);
            }
        }
        $newLogs = DB::table('resource_conflict_logs')->count() - $beforeLogs;
        $newNotices = DB::table('notifications')->count() - $beforeNotices;
        if ($newLogs !== 1 || $newNotices !== 1) {
            throw new RuntimeException('Auditoría o notificaciones incorrectas: '.$newLogs.'/'.$newNotices);
        }
        $audit = DB::table('resource_conflict_logs')->orderByDesc('id')->first();
        if ((int) $audit->attempted_by !== $loserFixture['actor_id'] || (int) $audit->sector_id !== $loserFixture['data']['sector_id']) {
            throw new RuntimeException('El intento no quedó atribuido al actor y sector rechazados.');
        }
        if ($loserFixture['mode'] === 'update') {
            $oldStart = $loser === 'a' ? '2026-11-18 10:00:00' : '2026-11-18 11:00:00';
            if (DB::table('shifts')->where('id', $loserFixture['shift_id'])->value('starts_at') !== $oldStart) {
                throw new RuntimeException('La edición rechazada alteró el turno anterior.');
            }
        }
        $readyA = json_decode(file_get_contents($dir.'/ready-a.json'), true, flags: JSON_THROW_ON_ERROR);
        $readyB = json_decode(file_get_contents($dir.'/ready-b.json'), true, flags: JSON_THROW_ON_ERROR);
        if ($readyA['connection_id'] === $readyB['connection_id']) {
            throw new RuntimeException('Los procesos deben usar conexiones distintas.');
        }
        $evidence['cases'][] = ['name' => $scenario['name'], 'passed' => true, 'results' => $results,
            'snapshots_before_reservation' => true, 'independent_connections' => [$readyA, $readyB],
            'one_reservation_per_resource' => true, 'committed_conflict_logs' => $newLogs, 'committed_notifications' => $newNotices];
        echo $scenario['name'].": PASS\n";
    }
} catch (Throwable $exception) {
    $failure = $exception;
    $evidence['error'] = $exception->getMessage();
} finally {
    foreach ($processes as $process) {
        if ($process->isRunning()) {
            $process->stop(1);
        }
    }
    try {
        if (isset($app)) {
            DB::disconnect();
        }
        if ($createdDatabase && preg_match('/^coquechas_hu07_test_[a-z0-9_]+$/', $database)) {
            $admin->exec('DROP DATABASE `'.$database.'`');
        }
        if ($createdUser) {
            $admin->exec('DROP USER '.$admin->quote($username)."@'127.0.0.1'");
        }
        $evidence['cleanup'] = ['temporary_database_dropped' => $createdDatabase, 'temporary_user_dropped' => $createdUser];
    } catch (Throwable $cleanupFailure) {
        $evidence['cleanup_error'] = $cleanupFailure->getMessage();
        $failure ??= $cleanupFailure;
    }
    foreach ($caseDirectories as $dir) {
        foreach (['fixture-a.json', 'fixture-b.json', 'ready-a.json', 'ready-b.json', 'go'] as $file) {
            if (is_file($dir.'/'.$file)) {
                unlink($dir.'/'.$file);
            }
        }
        if (is_dir($dir)) {
            rmdir($dir);
        }
    }
    if (is_dir($work)) {
        rmdir($work);
    }
    $evidence['passed'] = $failure === null;
    $evidence['checked_at'] = gmdate(DATE_ATOM);
    $evidenceFile = getenv('HU07_EVIDENCE_PATH') ?: $root.'/docs/HU-07-concurrency.json';
    file_put_contents($evidenceFile, json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}
if ($failure !== null) {
    fwrite(STDERR, $failure->getMessage().PHP_EOL);
    exit(1);
}
echo "Concurrencia MariaDB verificada; base y usuario temporales eliminados.\n";
