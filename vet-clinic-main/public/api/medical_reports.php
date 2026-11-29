<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/helpers.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function report_reply(int $code, array $body): never { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function report_text(array $input, string $key, int $max, bool $required = false): string {
    $value = trim((string)($input[$key] ?? ''));
    if ($required && $value === '') report_reply(422, ['success'=>false,'message'=>ucfirst(str_replace('_',' ',$key)).' is required.']);
    if (mb_strlen($value) > $max) report_reply(422, ['success'=>false,'message'=>ucfirst(str_replace('_',' ',$key))." must be at most $max characters."]);
    return $value;
}
$account = $_SESSION['account'] ?? null;
if (!is_array($account) || empty($account['id'])) report_reply(401, ['success'=>false,'message'=>'Please sign in again.']);
$uid = (int)$account['id']; $role = (string)($account['role'] ?? ''); $action = (string)($_GET['action'] ?? 'list');
try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'list') {
        if (!in_array($role, ['Administrator','Veterinarian','Veterinary Staff'], true)) report_reply(403, ['success'=>false,'message'=>'Clinic staff access only.']);
        $sql = "SELECT r.*, p.name AS pet_name, a.appointment_date, a.appointment_time, u.full_name AS veterinarian_name
                FROM medical_reports r
                JOIN pets p ON p.id=r.pet_id
                JOIN appointments a ON a.id=r.appointment_id
                JOIN users u ON u.id=r.veterinarian_id";
        if ($role === 'Veterinarian') {
            $q = $pdo->prepare($sql . " WHERE r.veterinarian_id=? ORDER BY r.created_at DESC");
            $q->execute([$uid]);
        } else {
            $q = $pdo->query($sql . " ORDER BY r.created_at DESC");
        }
        report_reply(200, ['success'=>true,'reports'=>$q->fetchAll()]);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'history') {
        if (!in_array($role, ['Administrator','Veterinarian','Veterinary Staff'], true)) report_reply(403, ['success'=>false,'message'=>'Clinic staff access only.']);
        $reportId = (int)($_GET['id'] ?? 0);
        if ($reportId < 1) report_reply(422, ['success'=>false,'message'=>'Choose a valid medical report.']);
        $check = $pdo->prepare('SELECT id,veterinarian_id FROM medical_reports WHERE id=?');
        $check->execute([$reportId]); $current = $check->fetch();
        if (!$current) report_reply(404, ['success'=>false,'message'=>'Medical report not found.']);
        if ($role === 'Veterinarian' && (int)$current['veterinarian_id'] !== $uid) report_reply(403, ['success'=>false,'message'=>'You can only view history for your assigned reports.']);
        $q = $pdo->prepare('SELECT id,report_snapshot,revision_at FROM medical_report_history WHERE report_id=? ORDER BY revision_at DESC,id DESC');
        $q->execute([$reportId]);
        $history = array_map(static function($row) {
            $snapshot = $row['report_snapshot'];
            if (is_string($snapshot)) { $decoded = json_decode($snapshot, true); $snapshot = is_array($decoded) ? $decoded : []; }
            $row['report_snapshot'] = is_array($snapshot) ? $snapshot : [];
            return $row;
        }, $q->fetchAll());
        report_reply(200, ['success'=>true,'history'=>$history]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $action !== 'save') report_reply(405, ['success'=>false,'message'=>'Unsupported report action.']);
    if ($role !== 'Veterinarian') report_reply(403, ['success'=>false,'message'=>'Only the assigned veterinarian can submit medical reports.']);
    $input = json_decode(file_get_contents('php://input') ?: '{}', true); if (!is_array($input)) $input = [];
    $appointmentId = (int)($input['appointment_id'] ?? 0); if ($appointmentId < 1) report_reply(422, ['success'=>false,'message'=>'Select a valid appointment.']);
    $diagnosis=report_text($input,'diagnosis',5000,true); $symptoms=report_text($input,'symptoms',5000,true); $observations=report_text($input,'observations',5000);
    $treatment=report_text($input,'treatment',5000,true); $medication=report_text($input,'medication',5000); $recommendations=report_text($input,'recommendations',5000);
    $followUp=trim((string)($input['follow_up_date'] ?? ''));
    if ($followUp !== '' && !valid_date_string($followUp)) report_reply(422,['success'=>false,'message'=>'Enter a valid follow-up date.']);
    if ($followUp !== '' && $followUp < date('Y-m-d')) report_reply(422,['success'=>false,'message'=>'Follow-up date cannot be in the past.']);
    $pdo->beginTransaction();
    try {
        // Lock and re-check the appointment in the same transaction as the report save.
        // This prevents a concurrent cancellation, reassignment, or completion from racing this write.
        $s=$pdo->prepare('SELECT id,pet_id,veterinarian_id,status FROM appointments WHERE id=? FOR UPDATE');
        $s->execute([$appointmentId]); $a=$s->fetch();
        if (!$a) {
            $pdo->rollBack();
            report_reply(404,['success'=>false,'message'=>'Appointment not found.']);
        }
        if ((int)$a['veterinarian_id'] !== $uid) {
            $pdo->rollBack();
            report_reply(403,['success'=>false,'message'=>'This appointment is not assigned to your veterinarian account.']);
        }
        $existing = $pdo->prepare('SELECT id,veterinarian_id FROM medical_reports WHERE appointment_id=? FOR UPDATE');
        $existing->execute([$appointmentId]); $existingReport = $existing->fetch();
        $isRevision = (bool)$existingReport;
        if ($isRevision && (int)$existingReport['veterinarian_id'] !== $uid) {
            $pdo->rollBack();
            report_reply(403,['success'=>false,'message'=>'Only the veterinarian who authored this report can revise it.']);
        }
        if ($a['status'] === 'Completed' && !$isRevision) {
            $pdo->rollBack();
            report_reply(409,['success'=>false,'message'=>'This completed appointment has no existing report to revise.']);
        }
        if (!in_array($a['status'], ['In Progress','Completed'], true)) {
            $pdo->rollBack();
            report_reply(409,['success'=>false,'message'=>'Start the appointment before submitting its medical report.']);
        }
        $pdo->prepare("INSERT INTO medical_reports (appointment_id,pet_id,veterinarian_id,diagnosis,symptoms,observations,treatment,medication,recommendations,follow_up_date) VALUES (?,?,?,?,?,?,?,?,?,?) ON CONFLICT (appointment_id) DO UPDATE SET pet_id=EXCLUDED.pet_id,veterinarian_id=EXCLUDED.veterinarian_id,diagnosis=EXCLUDED.diagnosis,symptoms=EXCLUDED.symptoms,observations=EXCLUDED.observations,treatment=EXCLUDED.treatment,medication=EXCLUDED.medication,recommendations=EXCLUDED.recommendations,follow_up_date=EXCLUDED.follow_up_date,updated_at=now()")
            ->execute([$appointmentId,(int)$a['pet_id'],$uid,$diagnosis,$symptoms,$observations,$treatment,$medication,$recommendations,$followUp!==''?$followUp:null]);
        if ($a['status'] === 'In Progress') {
            $pdo->prepare("UPDATE appointments SET status='Completed' WHERE id=?")->execute([$appointmentId]);
        }
        // Notify the owner only when the report is first submitted, not on every revision.
        if (!$isRevision) notify_appointment_owner($pdo,$appointmentId,'medical_report','Medical report available','The veterinarian has added a medical report for {pet}. You can view it in Medical Records.');
        $pdo->commit();
    } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    report_reply(200,['success'=>true,'message'=>$isRevision ? 'Medical report revision saved and the previous version archived.' : 'Medical report saved. The appointment is now completed.']);
} catch(Throwable $e) { error_log('Medical report API error: '.$e->getMessage()); report_reply(500,['success'=>false,'message'=>'Unable to save the medical report. Check that the medical_reports table exists.']); }
