<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// Only the current, database-revalidated authentication session is accepted.
$sessionUser = $_SESSION['account'] ?? null;
if (!is_array($sessionUser) || empty($sessionUser['id'])) respond(401, ['success'=>false, 'message'=>'Please sign in again.']);
$role = (string)($sessionUser['role'] ?? '');
if ($role !== 'Administrator') respond(403, ['success'=>false, 'message'=>'Only administrators can manage registered users.']);
$meId = (int)$sessionUser['id'];

const STAFF_ROLES = ['Veterinarian', 'Veterinary Staff'];

try {

    /* ---------- List (unchanged behaviour) ---------- */
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $stmt = $pdo->query('SELECT id, full_name, username, email, role, status, created_at FROM users ORDER BY created_at DESC, id DESC');
        respond(200, ['success'=>true, 'users'=>$stmt->fetchAll()]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(405, ['success'=>false, 'message'=>'Method not allowed.']);

    $in = json_decode(file_get_contents('php://input') ?: '{}', true); if (!is_array($in)) $in = [];
    $action = (string)($_GET['action'] ?? 'save');
    $id = (int)($in['id'] ?? 0);

    /* ---------- Create or update a user ---------- */
    if ($action === 'save') {
        $name = trim((string)($in['name'] ?? '')); $username = trim((string)($in['username'] ?? '')); $email = trim((string)($in['email'] ?? ''));
        $newRole = (string)($in['role'] ?? ''); $status = (string)($in['status'] ?? 'Active'); $password = (string)($in['password'] ?? '');
        if ($name === '' || mb_strlen($name) > 120) respond(422, ['success'=>false, 'message'=>'Enter the full name (up to 120 characters).']);
        if (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username)) respond(422, ['success'=>false, 'message'=>'Username must be 3-50 letters, numbers, dots, underscores or hyphens.']);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) respond(422, ['success'=>false, 'message'=>'Enter a valid email address.']);
        if (!in_array($status, ['Active', 'Inactive'], true)) respond(422, ['success'=>false, 'message'=>'Choose a valid status.']);
        if ($password !== '' && (strlen($password) < 8 || strlen($password) > 72)) respond(422, ['success'=>false, 'message'=>'Password must be between 8 and 72 bytes.']);

        $dup = $pdo->prepare('SELECT username, email FROM users WHERE (LOWER(username) = LOWER(?) OR LOWER(email) = LOWER(?)) AND id <> ? LIMIT 1');
        $dup->execute([$username, $email, $id]);
        if ($row = $dup->fetch()) respond(409, ['success'=>false, 'message'=>strcasecmp((string)$row['username'], $username) === 0 ? 'That username is already taken.' : 'An account with that email already exists.']);

        if ($id === 0) {                                                   // create: only clinic staff roles, never Administrator
            if (!in_array($newRole, STAFF_ROLES, true)) respond(422, ['success'=>false, 'message'=>'Choose Veterinarian or Veterinary Staff.']);
            if ($password === '') respond(422, ['success'=>false, 'message'=>'Enter a password of at least 8 characters.']);
            $pdo->beginTransaction();
            try {
                $newId = db_insert($pdo, 'INSERT INTO users (full_name, username, email, password_hash, role, status) VALUES (?,?,?,?,?,?)', [$name, $username, $email, password_hash($password, PASSWORD_DEFAULT), $newRole, $status]);
                // Existing appointments may have been created while no veterinarian account
                // was active. Assign those orphaned visits when the first active veterinarian
                // is added, so they can be started and completed by the responsible clinician.
                $assignedCount = 0;
                if ($newRole === 'Veterinarian' && $status === 'Active') {
                    // Match current_doctor(): the oldest active veterinarian is the clinic's
                    // selected doctor. Do not assign orphaned appointments to a newer account
                    // while the rest of the booking flow continues assigning them to the oldest.
                    $assignedVetId = (int)$pdo->query("SELECT id FROM users WHERE role='Veterinarian' AND status='Active' ORDER BY id LIMIT 1")->fetchColumn();
                    if ($assignedVetId > 0) {
                        $assign = $pdo->prepare("UPDATE appointments SET veterinarian_id=? WHERE veterinarian_id IS NULL AND status IN ('Pending','Confirmed','In Progress')");
                        $assign->execute([$assignedVetId]);
                        $assignedCount = $assign->rowCount();
                    }
                }
                $pdo->commit();
                $message = 'User added.';
                if ($assignedCount > 0) $message .= ' Assigned ' . $assignedCount . ' previously unassigned appointment(s) to the clinic\'s selected active veterinarian.';
                respond(201, ['success'=>true, 'message'=>$message, 'id'=>$newId, 'assigned_appointments'=>$assignedCount]);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        }

        $cur = $pdo->prepare('SELECT id, role, status, email FROM users WHERE id = ?'); $cur->execute([$id]); $row = $cur->fetch();
        if (!$row) respond(404, ['success'=>false, 'message'=>'User not found.']);
        if ($id === $meId && $status !== 'Active') respond(422, ['success'=>false, 'message'=>'You cannot deactivate your own account.']);
        $finalRole = (string)$row['role'];
        if (in_array($finalRole, STAFF_ROLES, true)) {
            if (!in_array($newRole, STAFF_ROLES, true)) respond(422, ['success'=>false, 'message'=>'Choose Veterinarian or Veterinary Staff.']);
            $finalRole = $newRole;
        }

        $replacementVetId = null;
        $leavingVeterinarian = $row['role'] === 'Veterinarian' && ($finalRole !== 'Veterinarian' || $status !== 'Active');
        if ($leavingVeterinarian) {
            $nextVet = $pdo->prepare("SELECT id FROM users WHERE role='Veterinarian' AND status='Active' AND id<>? ORDER BY id LIMIT 1");
            $nextVet->execute([$id]);
            $replacementVetId = $nextVet->fetchColumn();
            $openAppointments = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE veterinarian_id=? AND status IN ('Pending','Confirmed','In Progress')");
            $openAppointments->execute([$id]);
            if ((int)$openAppointments->fetchColumn() > 0 && !$replacementVetId) {
                respond(409, ['success'=>false, 'message'=>'This veterinarian has active appointments. Activate another veterinarian before deactivating or changing this account.']);
            }
        }

        $pdo->beginTransaction();
        try {
            $versionUpdate = $pdo->prepare('UPDATE users SET full_name=?, username=?, email=?, role=?, status=?, auth_version=auth_version+1, password_reset_token_hash=NULL, password_reset_expires=NULL WHERE id=? RETURNING auth_version');
            $versionUpdate->execute([$name, $username, $email, $finalRole, $status, $id]);
            $updatedAuthVersion = (int)$versionUpdate->fetchColumn();
            if ($password !== '') $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
            if ($row['role'] === 'Pet Owner') {
                $pdo->prepare('UPDATE pets SET owner_email=?, owner_name=? WHERE LOWER(TRIM(owner_email))=LOWER(TRIM(?))')
                    ->execute([$email, $name, (string)$row['email']]);
            }
            if ($replacementVetId) {
                $pdo->prepare("UPDATE appointments SET veterinarian_id=? WHERE veterinarian_id=? AND status IN ('Pending','Confirmed','In Progress')")
                    ->execute([(int)$replacementVetId, $id]);
            }
            $assignedCount = 0;
            $becameActiveVet = $finalRole === 'Veterinarian' && $status === 'Active'
                && ($row['role'] !== 'Veterinarian' || $row['status'] !== 'Active');
            if ($becameActiveVet) {
                // Also handle a staff account promoted to Veterinarian or a veterinarian
                // reactivated later. Keep orphaned visits aligned with current_doctor().
                $selectedVetId = (int)$pdo->query("SELECT id FROM users WHERE role='Veterinarian' AND status='Active' ORDER BY id LIMIT 1")->fetchColumn();
                if ($selectedVetId > 0) {
                    $assign = $pdo->prepare("UPDATE appointments SET veterinarian_id=? WHERE veterinarian_id IS NULL AND status IN ('Pending','Confirmed','In Progress')");
                    $assign->execute([$selectedVetId]);
                    $assignedCount = $assign->rowCount();
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        if ($id === $meId && isset($_SESSION['account']) && is_array($_SESSION['account'])) {
            $_SESSION['account']['name'] = $name;
            $_SESSION['account']['full_name'] = $name;
            $_SESSION['account']['username'] = $username;
            $_SESSION['account']['email'] = $email;
            $_SESSION['account']['role'] = $finalRole;
            $_SESSION['account']['status'] = $status;
            $_SESSION['account']['auth_version'] = $updatedAuthVersion;
        }
        $message = $password !== '' ? 'Changes saved and the password was reset.' : 'Changes saved.';
        if ($assignedCount > 0) $message .= ' Assigned ' . $assignedCount . ' previously unassigned appointment(s) to the clinic\'s selected active veterinarian.';
        respond(200, ['success'=>true, 'message'=>$message, 'id'=>$id, 'assigned_appointments'=>$assignedCount]);
    }

    /* ---------- Delete a staff account (owners and administrators are deactivated instead) ---------- */
    if ($action === 'delete') {
        if ($id === $meId) respond(422, ['success'=>false, 'message'=>'You cannot delete your own account.']);
        $cur = $pdo->prepare('SELECT role FROM users WHERE id = ?'); $cur->execute([$id]); $row = $cur->fetch();
        if (!$row) respond(404, ['success'=>false, 'message'=>'User not found.']);
        if (!in_array($row['role'], STAFF_ROLES, true)) respond(403, ['success'=>false, 'message'=>'Administrator and pet owner accounts cannot be deleted. Set them to Inactive instead.']);
        $history = $pdo->prepare('SELECT (SELECT COUNT(*) FROM medical_reports WHERE veterinarian_id=?) + (SELECT COUNT(*) FROM appointments WHERE veterinarian_id=?) + (SELECT COUNT(*) FROM vaccinations WHERE veterinarian_id=?)');
        $history->execute([$id, $id, $id]);
        if ((int)$history->fetchColumn() > 0) {
            $replacementVetId = null;
            if ($row['role'] === 'Veterinarian') {
                $nextVet = $pdo->prepare("SELECT id FROM users WHERE role='Veterinarian' AND status='Active' AND id<>? ORDER BY id LIMIT 1");
                $nextVet->execute([$id]);
                $replacementVetId = $nextVet->fetchColumn();
                $openAppointments = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE veterinarian_id=? AND status IN ('Pending','Confirmed','In Progress')");
                $openAppointments->execute([$id]);
                if ((int)$openAppointments->fetchColumn() > 0 && !$replacementVetId) {
                    respond(409, ['success'=>false, 'message'=>'This veterinarian has active appointments. Activate another veterinarian before deleting this account.']);
                }
            }
            $pdo->beginTransaction();
            try {
                if ($replacementVetId) {
                    $pdo->prepare("UPDATE appointments SET veterinarian_id=? WHERE veterinarian_id=? AND status IN ('Pending','Confirmed','In Progress')")
                        ->execute([(int)$replacementVetId, $id]);
                }
                $pdo->prepare("UPDATE users SET status='Inactive' WHERE id=?")->execute([$id]);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            respond(200, ['success'=>true, 'message'=>'This staff account is linked to clinic history, so it was deactivated instead of deleted.']);
        }
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        respond(200, ['success'=>true, 'message'=>'User deleted.']);
    }

    respond(400, ['success'=>false, 'message'=>'Unknown user action.']);
} catch (Throwable $e) {
    error_log('Users API error: '.$e->getMessage());
    respond(500, ['success'=>false, 'message'=>'Unable to process the request. Check the database connection and users table.']);
}
