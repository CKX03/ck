<?php
declare(strict_types=1);

/**
 * Queue worker: consumes events published by PatientManager / BillingManager.
 *
 *   php workers/queue_worker.php patient   # medcare.patient.created
 *   php workers/queue_worker.php payment   # medcare.payment.recorded
 *   (or: composer worker -- payment)
 *
 * The handlers below are the integration points (notifications, receipts, ERP sync...).
 * For now they only write an identifier-only log line - messages never contain PII.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/rabbitmq.php';
require_once __DIR__ . '/../includes/helpers.php';

$queues = [
    'patient' => QUEUE_PATIENT_CREATED,
    'payment' => QUEUE_PAYMENT_RECORDED,
];

$which = $argv[1] ?? '';
if (!isset($queues[$which])) {
    fwrite(STDERR, "Usage: php workers/queue_worker.php <" . implode('|', array_keys($queues)) . ">\n");
    exit(2);
}

echo "Worker listening on {$queues[$which]} (Ctrl+C to stop)\n";

rabbitmq_consume($queues[$which], static function (array $event) use ($which): void {
    log_crm_event('info', "Queue event processed ({$which})", [
        'tenant_id'  => $event['tenant_id'] ?? null,
        'patient_id' => $event['patient_id'] ?? null,
        'invoice_id' => $event['invoice_id'] ?? null,
        'reference'  => $event['reference_no'] ?? null,
    ]);
});
