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
    'columns' => [],
    'features' => [],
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

// Verify critical columns as well as table existence. This catches incomplete or
// outdated schema imports before a user encounters a broken feature.
$requiredColumns = [
    'users' => ['id','full_name','username','email','phone','address','avatar_path','password_hash','role','status','auth_version','password_reset_token_hash','password_reset_expires'],
    'pets' => ['id','name','species','breed','owner_name','owner_email','owner_phone','address','age','gender','notes','photo_path','created_by','created_at'],
    'appointments' => ['id','pet_id','veterinarian_id','appointment_date','appointment_time','purpose','status','notes','cancelled_by','created_at'],
    'medical_reports' => ['id','appointment_id','pet_id','veterinarian_id','diagnosis','symptoms','observations','treatment','medication','recommendations','follow_up_date','created_at','updated_at'],
    'medical_report_history' => ['id','report_id','appointment_id','pet_id','veterinarian_id','report_snapshot','revision_at'],
    'adoption_records' => ['id','pet_name','species','breed','age','gender','health_status','status','reason','adopter_name','adopted_at','photo_path','created_at'],
    'adoption_applications' => ['id','adoption_id','user_id','applicant_name','email','phone','address','message','status','staff_notes','reviewed_by','reviewed_at','created_at'],
    'notifications' => ['id','user_id','appointment_id','type','title','message','is_read','created_at'],
    'vaccinations' => ['id','pet_id','vaccine','date_given','next_due','veterinarian_id','notes','created_at'],
    'clinic_settings' => ['id','clinic_name','email','phone','address','updated_at'],
    'clinic_closures' => ['id','closure_date','start_time','end_time','type','reason','created_by','created_at'],
    'photo_cleanup_queue' => ['id','object_path','attempts','updated_at'],
    'auth_rate_limits' => ['bucket_key','window_started_at','attempts'],
    'php_sessions' => ['id','data','updated_at']
];
try {
    $presentColumns = [];
    foreach ($pdo->query("SELECT table_name,column_name FROM information_schema.columns WHERE table_schema='public'")->fetchAll() as $column) {
        $presentColumns[(string)$column['table_name']][(string)$column['column_name']] = true;
    }
    foreach ($requiredColumns as $table => $columns) {
        $out['columns'][$table] = !array_diff($columns, array_keys($presentColumns[$table] ?? []));
    }
} catch (Throwable $e) {
    error_log('Health check failed for schema columns: ' . $e->getMessage());
    foreach ($requiredColumns as $table => $_) $out['columns'][$table] = false;
}
// Verify the database-side workflow protections introduced by migrations.
try {
    $features = $pdo->query("SELECT
        EXISTS (SELECT 1 FROM pg_trigger WHERE tgrelid='public.medical_reports'::regclass AND tgname='medical_report_revision_before_update' AND NOT tgisinternal) AS medical_report_history_trigger,
        EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.medical_reports'::regclass AND conname='medical_reports_pet_id_fkey' AND confdeltype='r') AS medical_report_pet_delete_restrict,
        EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.adoption_records'::regclass AND conname='adoption_records_status_check' AND pg_get_constraintdef(oid) ILIKE '%Returned%') AS adoption_returned_status,
        to_regclass('public.photo_cleanup_queue_retry_idx') IS NOT NULL AS photo_cleanup_retry_index,
        to_regclass('public.idx_appointments_vet_schedule') IS NOT NULL AS veterinarian_schedule_index,
        to_regclass('public.idx_adoption_records_status_created') IS NOT NULL AS adoption_listing_index")->fetch(PDO::FETCH_ASSOC);
    foreach ($features ?: [] as $name => $enabled) $out['features'][$name] = filter_var($enabled, FILTER_VALIDATE_BOOLEAN);
} catch (Throwable $e) {
    error_log('Health check failed for workflow database features: ' . $e->getMessage());
    foreach (['medical_report_history_trigger','medical_report_pet_delete_restrict','adoption_returned_status','photo_cleanup_retry_index','veterinarian_schedule_index','adoption_listing_index'] as $name) $out['features'][$name] = false;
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
    && !in_array(false, $out['columns'], true)
    && !in_array(false, $out['features'], true)
    && $out['sessions_table']
    && $out['storage_configured']
    && $out['storage_bucket'];
http_response_code($out['ok'] ? 200 : 503);
echo json_encode($out);
