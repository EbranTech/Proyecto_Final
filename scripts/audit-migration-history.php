<?php

// Read-only diagnostic. Does not mark migrations or alter tables.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$files = array_map(static fn (string $file): string => pathinfo($file, PATHINFO_FILENAME), glob($root.'/database/migrations/*.php') ?: []);
$registered = Schema::hasTable('migrations') ? DB::table('migrations')->pluck('migration')->all() : [];
echo json_encode([
    'connection' => DB::connection()->getDriverName(),
    'database' => DB::connection()->getDatabaseName(),
    'files_not_recorded' => array_values(array_diff($files, $registered)),
    'recorded_without_matching_file' => array_values(array_diff($registered, $files)),
    'report_tables' => [
        'reports' => Schema::hasTable('reports'), 'report_followups' => Schema::hasTable('report_followups'),
        'report_evidences' => Schema::hasTable('report_evidences'),
        'storage_disk' => Schema::hasColumn('report_evidences', 'storage_disk'),
    ],
    'note' => 'Pending file names do not prove missing tables. Compare schema and migration history before a general migrate.',
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
