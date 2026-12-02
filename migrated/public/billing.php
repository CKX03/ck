<?php
declare(strict_types=1);

/**
 * MedCare CRM - Billing & Invoices Page (PHP 8.3 / PDO)
 *
 * Migration fixes (compatibility only): strict_types, null-safe $_POST/$_GET reads,
 * explicit casts (DECIMAL columns arrive as strings; number_format() needs float),
 * BillingManager now uses PDO. Business logic unchanged.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../classes/BillingManager.php';

require_login();
$tenant_id = current_tenant_id();
$billing   = new BillingManager($tenant_id, true);
$notice    = '';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string) ($_POST['action'] ?? '');

if ($method === 'POST' && $action === 'record_payment') {
    $res = $billing->recordPayment(
        (int) ($_POST['invoice_id'] ?? 0),
        (float) ($_POST['amount'] ?? 0),
        (string) ($_POST['payment_method'] ?? ''),
        current_user_id(),
        (string) ($_POST['card_number'] ?? '')
    );
    if (isset($res['error'])) {
        $notice = 'Payment error: ' . $res['error'];
    } else {
        $notice = 'Payment recorded (' . $res['reference_no'] . '). New status: ' . $res['status'];
    }
}

if ($method === 'POST' && $action === 'preview_total') {
    $calc = calculate_invoice_total(
        (float) ($_POST['discount_percent'] ?? 0),
        (float) ($_POST['subtotal'] ?? 0),
        (float) ($_POST['insurance_coverage'] ?? 0)
    );
    $notice = 'Preview Total Due: $' . number_format($calc['total_due'], 2)
            . ' (Tax: $' . number_format($calc['tax_amount'], 2) . ')';
}

$status   = isset($_GET['status']) ? (string) $_GET['status'] : null;
$invoices = $billing->listInvoices($status);
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Billing - <?php echo htmlspecialchars(APP_NAME); ?></title>
</head>
<body>
    <h1>Billing &amp; Invoices (Clinic Tenant #<?php echo $tenant_id; ?>)</h1>
    <p><a href="index.php">Home</a> | <a href="patients.php">Patients</a> | <a href="appointments.php">Appointments</a> | <a href="reports.php">Reports</a></p>

    <?php if ($notice != ''): ?>
        <p><strong><?php echo htmlspecialchars($notice); ?></strong></p>
    <?php endif; ?>

    <table border="1" cellpadding="6">
        <tr>
            <th>Invoice #</th>
            <th>MRN</th>
            <th>Patient</th>
            <th>Subtotal</th>
            <th>Discount %</th>
            <th>Insurance</th>
            <th>Tax</th>
            <th>Total Due</th>
            <th>Paid</th>
            <th>Status</th>
        </tr>
        <?php foreach ($invoices as $inv): ?>
        <tr>
            <td><?php echo htmlspecialchars($inv['invoice_no']); ?></td>
            <td><?php echo htmlspecialchars($inv['mrn']); ?></td>
            <td><?php echo htmlspecialchars($inv['first_name'] . ' ' . $inv['last_name']); ?></td>
            <td>$<?php echo number_format((float) $inv['subtotal'], 2); ?></td>
            <td><?php echo number_format((float) $inv['discount_percent'], 2); ?>%</td>
            <td>$<?php echo number_format((float) $inv['insurance_coverage'], 2); ?></td>
            <td>$<?php echo number_format((float) $inv['tax_amount'], 2); ?></td>
            <td>$<?php echo number_format((float) $inv['total_due'], 2); ?></td>
            <td>$<?php echo number_format((float) $inv['amount_paid'], 2); ?></td>
            <td><?php echo htmlspecialchars($inv['status']); ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
