<?php

// Proceso auxiliar exclusivo de scripts/verify-hu07-concurrency.php.
use App\Exceptions\ResourceConflictException;
use App\Models\Person;
use App\Models\Sector;
use App\Models\Shift;
use App\Models\User;
use App\Services\ShiftService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

$database = (string) getenv('DB_DATABASE');
if (getenv('APP_ENV') !== 'testing' || ! preg_match('/^coquechas_hu07_test_[a-z0-9_]+$/', $database)) {
    fwrite(STDERR, "El worker solo admite una base temporal de HU-07.\n");
    exit(1);
}
$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (DB::connection()->getDatabaseName() !== $database || DB::connection()->getDriverName() !== 'mysql') {
    throw new RuntimeException('La conexión del worker no es la base temporal esperada.');
}
DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
DB::statement('SET SESSION innodb_lock_wait_timeout = 8');
DB::statement("SET time_zone = '+00:00'");
Gate::define('manage-shifts', fn (User $user, ?Sector $sector = null): bool => true);
$fixture = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$barrier = $argv[2];
$label = $argv[3];
$user = User::query()->findOrFail($fixture['user_id']);
$user->setRelation('person', Person::query()->findOrFail($fixture['actor_id']));
$armed = true;
DB::listen(function (QueryExecuted $event) use (&$armed, $barrier, $label): void {
    $sql = strtolower($event->sql);
    $isSnapshotRead = str_contains($sql, 'from `people`') || str_contains($sql, '`shift_resources`');
    if (! $armed || $event->connection->transactionLevel() === 0 || ! str_starts_with(ltrim($sql), 'select')
        || str_contains($sql, 'for update') || ! $isSnapshotRead) {
        return;
    }
    $armed = false;
    $pdo = $event->connection->getPdo();
    file_put_contents($barrier.'/ready-'.$label.'.json', json_encode([
        'connection_id' => (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn(),
        'isolation' => $pdo->query('SELECT @@tx_isolation')->fetchColumn(),
    ], JSON_THROW_ON_ERROR));
    // Ambos procesos ya tienen una instantánea anterior a cualquier reserva nueva.
    $deadline = microtime(true) + 20;
    while (! is_file($barrier.'/go')) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Se agotó la barrera de concurrencia.');
        }
        usleep(10000);
    }
});
try {
    $service = app(ShiftService::class);
    $shift = $fixture['mode'] === 'update'
        ? $service->update(Shift::query()->findOrFail($fixture['shift_id']), $fixture['data'], $fixture['resource_ids'], $user)
        : $service->create($fixture['data'], $fixture['resource_ids'], $user);
    $result = ['status' => $fixture['mode'] === 'update' ? 200 : 201, 'shift_id' => $shift->id];
} catch (ResourceConflictException $exception) {
    $result = ['status' => 409, 'type' => 'resource_conflict', 'resource_id' => $exception->conflict['resource_id']];
} catch (Throwable $exception) {
    $result = ['status' => 500, 'error' => $exception::class, 'message' => $exception->getMessage()];
}
echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
exit($result['status'] === 500 ? 1 : 0);
