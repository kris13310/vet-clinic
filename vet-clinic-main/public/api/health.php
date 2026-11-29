<?php
declare(strict_types=1);
/** Open https://YOUR-SITE/api/health.php after deploying: every value should be true. Reveals no secrets. */
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
set_exception_handler(static function (Throwable $e): void { error_log($e->getMessage()); http_response_code(500); echo json_encode(['ok' => false, 'error' => getenv('APP_DEBUG') ? $e->getMessage() : 'Server error. Set APP_DEBUG=1 in Vercel to see details.']); });
require_once dirname(__DIR__) . '/config.php';   // answers with an error message itself if the database cannot be reached
require_once __DIR__ . '/helpers.php';
$requiredTables = [
    'users', 'pets', 'appointments', 'vaccinations', 'adoption_records',
    'adoption_applications', 'clinic_settings', 'notifications',
    'clinic_closures', 'medical_reports', 'medical_report_history',
    'photo_cleanup_queue', 'auth_rate_limits'
];
$out = [
    'database' => true,
    'tables' => [],
    'sessions_table' => false,
    'storage_configured' => (bool)(getenv('SUPABASE_URL') && getenv('SUPABASE_SERVICE_KEY')),
    'storage_bucket' => false,
    'timezone' => date_default_timezone_get()
];
foreach ($requiredTables as $table) {
    try {
        // Names are from the fixed allowlist above, never from request input.
        $pdo->query("SELECT 1 FROM {$table} LIMIT 1");
        $out['tables'][$table] = true;
    } catch (Throwable $e) {
        error_log("Health check failed for table {$table}: " . $e->getMessage());
        $out['tables'][$table] = false;
    }
}
try {
    $pdo->query('SELECT 1 FROM php_sessions LIMIT 1');
    $out['sessions_table'] = true;
} catch (Throwable $e) {
    error_log('Health check failed for php_sessions: ' . $e->getMessage());
}
if ($out['storage_configured']) {
    try {
        [$code] = storage_call('GET', 'bucket/' . rawurlencode(storage_bucket()));
        $out['storage_bucket'] = $code === 200;
    } catch (Throwable $e) {
        error_log('Health check failed for Storage bucket: ' . $e->getMessage());
    }
}
$out['ok'] = !in_array(false, $out['tables'], true)
    && $out['sessions_table']
    && $out['storage_configured']
    && $out['storage_bucket'];
http_response_code($out['ok'] ? 200 : 503);
echo json_encode($out);
