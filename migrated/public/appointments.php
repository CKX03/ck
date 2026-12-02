<?php
declare(strict_types=1);

/**
 * MedCare CRM - Appointments Page (PHP 8.3 / PDO)
 * Used in Module 3 Change Request (MED-102): Follow-up scheduling & consultation fee summary.
 *
 * Migration fixes (compatibility only): db_escape()/string-built SQL -> PDO prepared
 * statements, strict_types-safe casts, null-safe $_POST/$_GET reads, number_format() on
 * DECIMAL strings cast to float. visit_type is checked against the ENUM values so an
 * invalid value cannot be silently stored as ''.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/helpers.php';

require_login();
$tenant_id = current_tenant_id();
$notice    = '';

const VISIT_TYPES = ['consultation', 'follow_up', 'lab_review', 'vaccination'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'schedule') {
    $patient_id = (int) ($_POST['patient_id'] ?? 0);
    $doctor_id  = (int) ($_POST['doctor_id'] ?? 0);
    $appt_date  = trim((string) ($_POST['appointment_date'] ?? ''));
    $visit_type = (string) ($_POST['visit_type'] ?? '');
    $complaint  = sanitize_input((string) ($_POST['chief_complaint'] ?? ''));
    $fee        = (float) ($_POST['consultation_fee'] ?? 0);

    $appt_dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $appt_date)
        ?: DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $appt_date)
        ?: DateTimeImmutable::createFromFormat('Y-m-d H:i', $appt_date);

    // MED-102: verify $patient_id and $doctor_id belong to $tenant_id before inserting.
    $patient_row = db_fetch_one(
        'SELECT id FROM patients WHERE id = :id AND tenant_id = :tenant_id LIMIT 1',
        ['id' => $patient_id, 'tenant_id' => $tenant_id]
    );
    $doctor_row = db_fetch_one(
        'SELECT id FROM users WHERE id = :id AND tenant_id = :tenant_id LIMIT 1',
        ['id' => $doctor_id, 'tenant_id' => $tenant_id]
    );

    if ($patient_row === null || $doctor_row === null || $appt_dt === false
        || !in_array($visit_type, VISIT_TYPES, true)) {
        $notice = 'Could not schedule appointment.';
    } else {
        $inserted = db_execute(
            'INSERT INTO appointments '
            . '(tenant_id, patient_id, doctor_id, appointment_date, visit_type, status, chief_complaint, consultation_fee) '
            . "VALUES (:tenant_id, :patient_id, :doctor_id, :appt_date, :visit_type, 'scheduled', :complaint, :fee)",
            [
                'tenant_id'  => $tenant_id,
                'patient_id' => $patient_id,
                'doctor_id'  => $doctor_id,
                'appt_date'  => $appt_dt->format('Y-m-d H:i:s'),
                'visit_type' => $visit_type,
                'complaint'  => $complaint,
                'fee'        => $fee,
            ]
        );
        $notice = $inserted === 1 ? 'Appointment scheduled.' : 'Could not schedule appointment.';
    }
}

$filter_status = trim((string) ($_GET['status'] ?? ''));
$sql = 'SELECT a.*, p.mrn, p.first_name, p.last_name, u.full_name AS doctor_name '
     . 'FROM appointments a '
     . 'JOIN patients p ON p.id = a.patient_id AND p.tenant_id = a.tenant_id '
     . 'JOIN users u ON u.id = a.doctor_id AND u.tenant_id = a.tenant_id '
     . 'WHERE a.tenant_id = :tenant_id';
$params = ['tenant_id' => $tenant_id];

if ($filter_status !== '') {
    $sql .= ' AND a.status = :status';
    $params['status'] = $filter_status;
}
$sql .= ' ORDER BY a.appointment_date DESC';

$appointments = db_fetch_all($sql, $params);
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Appointments - <?php echo htmlspecialchars(APP_NAME); ?></title>
</head>
<body>
    <h1>Appointments (Clinic Tenant #<?php echo $tenant_id; ?>)</h1>
    <p><a href="index.php">Home</a> | <a href="patients.php">Patients</a> | <a href="billing.php">Billing</a> | <a href="reports.php">Reports</a></p>

    <?php if ($notice != ''): ?>
        <p><strong><?php echo htmlspecialchars($notice); ?></strong></p>
    <?php endif; ?>

    <table border="1" cellpadding="6">
        <tr>
            <th>Date</th>
            <th>MRN</th>
            <th>Patient</th>
            <th>Doctor</th>
            <th>Type</th>
            <th>Fee</th>
            <th>Status</th>
        </tr>
        <?php foreach ($appointments as $a): ?>
        <tr>
            <td><?php echo htmlspecialchars($a['appointment_date']); ?></td>
            <td><?php echo htmlspecialchars($a['mrn']); ?></td>
            <td><?php echo htmlspecialchars($a['first_name'] . ' ' . $a['last_name']); ?></td>
            <td><?php echo htmlspecialchars($a['doctor_name']); ?></td>
            <td><?php echo htmlspecialchars($a['visit_type']); ?></td>
            <td>$<?php echo number_format((float) $a['consultation_fee'], 2); ?></td>
            <td><?php echo htmlspecialchars($a['status']); ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
