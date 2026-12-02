<?php
declare(strict_types=1);

/**
 * MedCare CRM - Patients Directory (PHP 8.3)
 * Ticket MED-101: cross-tenant leak + status '0' comparison are fixed in PatientManager.
 * Module 7 follow-up: move the inline stats into a service.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../classes/PatientManager.php';

require_login();

$tenantId = current_tenant_id();
$manager  = new PatientManager(db_connect(), $tenantId, true);
$message  = '';

/** Escape for HTML output; tolerates null/int values (PHP 8.1+ deprecates null in htmlspecialchars). */
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Read a scalar string from a superglobal array; arrays (e.g. ?q[]=x) become ''. */
function input_string(array $source, string $key): string
{
    $value = $source[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

// Inline patient creation (still mixed controller + view; extract in Module 7)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && input_string($_POST, 'action') === 'create_patient') {
    $res = $manager->createPatient($_POST);
    $message = isset($res['error'])
        ? 'Error: ' . $res['error']
        : 'Patient created with ID #' . $res['id'];
}

// Undefined-index warnings fixed with null-safe defaults
$keyword = input_string($_GET, 'q');
$status  = input_string($_GET, 'status');

$patients = $manager->searchPatients($keyword, $status);

// Inline stats (strict comparisons)
$activeCount  = 0;
$pendingCount = 0;
foreach ($patients as $p) {
    match ($p['status']) {
        'active'  => $activeCount++,
        'pending' => $pendingCount++,
        default   => null,
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Patients - <?= e(APP_NAME) ?></title>
</head>
<body>
    <h1>Patients Directory (Clinic Tenant #<?= $tenantId ?>)</h1>
    <p>
        <a href="index.php">Home</a> |
        <a href="appointments.php">Appointments</a> |
        <a href="billing.php">Billing</a> |
        <a href="reports.php">Reports</a>
    </p>

    <?php if ($message !== ''): ?>
        <p><strong><?= e($message) ?></strong></p>
    <?php endif; ?>

    <form method="get" action="patients.php">
        <input type="text" name="q" value="<?= e($keyword) ?>" placeholder="Search name or MRN">
        <select name="status">
            <option value="">All Statuses</option>
            <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option>
            <option value="pending" <?= $status === 'pending' ? 'selected' : '' ?>>Pending</option>
            <option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>Inactive</option>
        </select>
        <button type="submit">Search</button>
    </form>

    <p>Showing <?= count($patients) ?> patients (Active: <?= $activeCount ?>, Pending: <?= $pendingCount ?>)</p>

    <table border="1" cellpadding="6">
        <tr>
            <th>MRN</th>
            <th>Tenant</th>
            <th>Full Name</th>
            <th>DOB</th>
            <th>Phone</th>
            <th>Insurance</th>
            <th>Status</th>
        </tr>
        <?php foreach ($patients as $p): ?>
        <tr>
            <td><?= e($p['mrn']) ?></td>
            <td><?= (int) $p['tenant_id'] ?></td>
            <td><?= e($p['full_name']) ?></td>
            <td><?= e($p['dob']) ?></td>
            <td><?= e($p['phone']) ?></td>
            <td><?= e($p['insurance_provider']) ?></td>
            <td><?= e($p['status']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
