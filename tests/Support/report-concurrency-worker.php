<?php

use App\Exceptions\ReportStateConflictException;
use App\Models\Person;
use App\Models\Report;
use App\Models\Sector;
use App\Models\User;
use App\Services\ReportService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (app()->environment() !== 'testing' || ! preg_match('/^coquechas_reports_test_[a-z0-9_]+$/', DB::connection()->getDatabaseName())) {
    throw new RuntimeException('Se requiere la base temporal de reportes.');
}
$fixture = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$directory = $argv[2];
$label = $argv[3];
Gate::define('manage-reports', fn (User $user, ?Sector $sector = null): bool => true);
Gate::define('create-reports', fn (User $user, ?Sector $sector = null): bool => true);
$user = User::findOrFail($fixture['user_id']);
$user->setRelation('person', Person::findOrFail($fixture['actor_id']));
DB::beginTransaction();
DB::table('reports')->count(); // Open an old REPEATABLE READ snapshot before either writer.
file_put_contents($directory.'/ready-'.$label, 'ready');
$deadline = microtime(true) + 20;
while (! is_file($directory.'/go')) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Timeout de barrera');
    }
    usleep(10000);
}
try {
    if ($fixture['mode'] === 'create') {
        $report = app(ReportService::class)->create($fixture['data'], [], $user);
    } else {
        $report = app(ReportService::class)->followup(Report::findOrFail($fixture['report_id']), $fixture['data'], [], $user);
    }
    DB::commit();
    echo json_encode(['status' => 201, 'report_id' => $report->id, 'report_number' => $report->report_number]);
} catch (ReportStateConflictException $exception) {
    DB::rollBack();
    echo json_encode(['status' => 409, 'current_status' => $exception->currentStatus]);
}
