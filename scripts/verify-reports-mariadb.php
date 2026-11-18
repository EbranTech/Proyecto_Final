<?php

// Creates a private, limited test database. Never reads or resets the application database.
use App\Models\Person;
use App\Models\Report;
use App\Models\Sector;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
$host = getenv('REPORTS_TEST_DB_HOST') ?: '127.0.0.1';
$port = getenv('REPORTS_TEST_DB_PORT') ?: '3308';
if (! in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
    throw new RuntimeException('Solo se admite MariaDB local.');
}
$admin = new PDO('mysql:host='.$host.';port='.$port.';charset=utf8mb4',
    getenv('REPORTS_TEST_ADMIN_USER') ?: 'root', getenv('REPORTS_TEST_ADMIN_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]);
$version = (string) $admin->query('SELECT VERSION()')->fetchColumn();
if (! str_contains($version, 'MariaDB')) {
    throw new RuntimeException('Esta prueba requiere MariaDB.');
}
$suffix = gmdate('YmdHis').'_'.bin2hex(random_bytes(3));
$database = 'coquechas_reports_test_'.$suffix;
$username = 'rep_'.bin2hex(random_bytes(4));
$password = bin2hex(random_bytes(20));
$work = sys_get_temp_dir().'/reports_'.$suffix;
if (! mkdir($work, 0777, true)) {
    throw new RuntimeException('No se pudo preparar el directorio temporal.');
}
$createdDatabase = $createdUser = false;
$processes = [];
$directories = [];
$result = ['engine' => $version, 'temporary_database' => $database, 'cases' => []];
$failure = null;
try {
    $admin->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $createdDatabase = true;
    $admin->exec('CREATE USER '.$admin->quote($username)."@'127.0.0.1' IDENTIFIED BY ".$admin->quote($password));
    $createdUser = true;
    $admin->exec('GRANT ALL PRIVILEGES ON `'.$database.'`.* TO '.$admin->quote($username)."@'127.0.0.1'");
    $env = [
        'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
        'APP_CONFIG_CACHE' => $work.'/no-config.php', 'DB_CONNECTION' => 'mysql', 'DB_URL' => '',
        'DB_HOST' => $host, 'DB_PORT' => (string) $port, 'DB_DATABASE' => $database,
        'DB_USERNAME' => $username, 'DB_PASSWORD' => $password, 'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
    ];
    // PHPUnit inherits these values; phpunit.xml defaults do not override existing env.
    $tests = new Process([PHP_BINARY, $root.'/vendor/phpunit/phpunit/phpunit', '--filter=Report', '--colors=never',
        '--log-junit', $work.'/tests.xml'], $root, $env, null, 120);
    $tests->run();
    if (! $tests->isSuccessful()) {
        throw new RuntimeException('Fallaron las pruebas en la base temporal: '.$tests->getOutput().' '.$tests->getErrorOutput());
    }
    $junit = simplexml_load_file($work.'/tests.xml');
    $suite = $junit->testsuite;
    $result['feature_tests'] = ['tests' => (int) $suite['tests'], 'assertions' => (int) $suite['assertions'],
        'failures' => (int) $suite['failures'], 'errors' => (int) $suite['errors']];
    foreach ($env as $key => $value) {
        putenv($key.'='.$value);
        $_ENV[$key] = $_SERVER[$key] = $value;
    }
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    if (DB::connection()->getDatabaseName() !== $database) {
        throw new RuntimeException('Conexión temporal incorrecta.');
    }
    if (Artisan::call('migrate', ['--force' => true]) !== 0) {
        throw new RuntimeException('No se pudo migrar la base temporal.');
    }
    foreach (['pending', 'in_progress', 'create'] as $index => $state) {
        $dir = $work.'/case-'.$index;
        mkdir($dir);
        $directories[] = $dir;
        $sector = Sector::create(['name' => 'Concurrencia '.$state, 'status' => 'active']);
        $owner = Person::create(['first_name' => 'Vecino', 'last_name' => $state, 'document_number' => 'OWNER-'.$index, 'status' => 'active']);
        $report = $state !== 'create' ? Report::create(['report_number' => 'REP-RACE-'.$index, 'sector_id' => $sector->id,
            'reporter_id' => $owner->id, 'category' => 'other', 'description' => 'Concurrencia', 'reported_at' => now(), 'status' => $state]) : null;
        $before = DB::table('report_followups')->count();
        $beforeNotices = DB::table('notifications')->count();
        $workers = [];
        foreach (['a', 'b'] as $label) {
            $actor = Person::create(['first_name' => 'Actor', 'last_name' => $index.$label, 'document_number' => 'RACE-'.$index.$label, 'status' => 'active']);
            $user = User::factory()->create();
            $data = $state === 'create'
                ? ['sector_id' => $sector->id, 'category' => 'other', 'description' => 'Creación paralela', 'reported_at' => '2026-01-01T08:00:00-06:00']
                : ['expected_status' => $state, 'status' => Report::NEXT[$state], 'comment' => 'Coordinador '.$label];
            $fixture = ['mode' => $state === 'create' ? 'create' : 'followup', 'user_id' => $user->id, 'actor_id' => $actor->id,
                'report_id' => $report?->id, 'data' => $data];
            file_put_contents($dir.'/fixture-'.$label.'.json', json_encode($fixture, JSON_THROW_ON_ERROR));
            $workers[$label] = new Process([PHP_BINARY, $root.'/tests/Support/report-concurrency-worker.php',
                $dir.'/fixture-'.$label.'.json', $dir, $label], $root, $env, null, 45);
            $processes[] = $workers[$label];
            $workers[$label]->start();
        }
        $deadline = microtime(true) + 20;
        while (! is_file($dir.'/ready-a') || ! is_file($dir.'/ready-b')) {
            foreach ($workers as $process) {
                if (! $process->isRunning()) {
                    throw new RuntimeException('Worker terminó antes de la barrera: '.$process->getOutput().' '.$process->getErrorOutput());
                }
            }
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Timeout de concurrencia');
            }
            usleep(10000);
        }
        file_put_contents($dir.'/go', 'go');
        $responses = [];
        foreach ($workers as $label => $process) {
            $process->wait();
            if (! $process->isSuccessful()) {
                throw new RuntimeException($process->getOutput().' '.$process->getErrorOutput());
            }
            $responses[$label] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }
        $statuses = array_column($responses, 'status');
        sort($statuses);
        $expected = $state === 'create' ? [201, 201] : [201, 409];
        $changes = $state === 'create' ? 2 : 1;
        if ($statuses !== $expected || DB::table('report_followups')->count() - $before !== $changes
            || DB::table('notifications')->count() - $beforeNotices !== $changes) {
            throw new RuntimeException('Doble cambio o historial/notificación incorrectos: '.json_encode($responses));
        }
        if ($report !== null && $report->fresh()->status !== Report::NEXT[$state]) {
            throw new RuntimeException('Estado final incorrecto.');
        }
        if ($state === 'create' && $responses['a']['report_number'] === $responses['b']['report_number']) {
            throw new RuntimeException('Números repetidos.');
        }
        $result['cases'][] = ['name' => $state === 'create' ? 'parallel-report-numbers' : 'parallel-'.$state.'-transition',
            'passed' => true, 'responses' => $statuses, 'history_records' => $changes, 'notifications' => $changes];
    }
} catch (Throwable $exception) {
    $failure = $exception;
} finally {
    foreach ($processes as $process) {
        if ($process->isRunning()) {
            $process->stop(1);
        }
    }
    if (isset($app)) {
        DB::disconnect();
    }
    // Names originate only in this script and match a fixed temporary prefix.
    if ($createdDatabase && preg_match('/^coquechas_reports_test_[a-z0-9_]+$/', $database)) {
        $admin->exec('DROP DATABASE `'.$database.'`');
    }
    if ($createdUser) {
        $admin->exec('DROP USER '.$admin->quote($username)."@'127.0.0.1'");
    }
    foreach ($directories as $dir) {
        foreach (glob($dir.'/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($dir);
    }
    foreach (glob($work.'/*') ?: [] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    rmdir($work);
}
if ($failure) {
    throw $failure;
}
$result['cleanup'] = 'Temporary database and user dropped; application database untouched.';
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
