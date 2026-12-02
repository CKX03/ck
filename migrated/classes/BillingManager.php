<?php
declare(strict_types=1);

/**
 * BillingManager (PHP 8.3 / PDO / MariaDB)
 *
 * Migration notes (compatibility only; payment rules are unchanged):
 *  - PHP 4-style constructor -> __construct() with promoted readonly property.
 *  - mysql_* / db_escape() -> PDO prepared statements via db_* helpers.
 *  - create_function() -> static closure with the spaceship operator.
 *  - count(null) TypeError -> countBillableItems() takes ?array.
 *  - recordPayment(): INSERT payments + UPDATE invoices now run in ONE transaction
 *    (no orphaned payment if the invoice update fails). The invoice row is locked
 *    with FOR UPDATE so concurrent payments cannot overwrite each other.
 *  - PCI DSS: the raw card number is no longer passed to the logger.
 *  - NOT changed (MED-103, separate ticket): zero/negative amounts and overpayment
 *    are still accepted.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../config/redis.php';
require_once __DIR__ . '/../config/rabbitmq.php';

class BillingManager
{
    /**
     * $useServices enables the Redis invoice-list cache and the RabbitMQ "payment recorded"
     * event. Default false keeps tests and CLI scripts on the database only.
     */
    public function __construct(
        private readonly int $tenantId,
        private readonly bool $useServices = false,
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listInvoices(?string $status = null): array
    {
        $sql = 'SELECT i.*, p.first_name, p.last_name, p.mrn '
             . 'FROM invoices i '
             . 'JOIN patients p ON p.id = i.patient_id AND p.tenant_id = i.tenant_id '
             . 'WHERE i.tenant_id = :tenant_id';
        $params = ['tenant_id' => $this->tenantId];

        if ($status !== null && $status !== '') {
            $sql .= ' AND i.status = :status';
            $params['status'] = $status;
        }

        $load = static function () use ($sql, $params): array {
            $invoices = db_fetch_all($sql, $params);

            if (count($invoices) > 1) {
                usort(
                    $invoices,
                    static fn (array $a, array $b): int => (float) $b['total_due'] <=> (float) $a['total_due']
                );
            }

            return $invoices;
        };

        if (!$this->useServices) {
            return $load();
        }

        // Redis: tenant-scoped key; falls back to the database if Redis is down.
        return cache_remember(
            cache_key($this->tenantId, 'invoices', 'list', (string) $status),
            CACHE_TTL_INVOICE_LIST,
            $load
        );
    }

    /**
     * Record a patient payment against an invoice.
     *
     * @return array{error: string}|array{reference_no: string, new_paid: float, status: string}
     */
    public function recordPayment(
        int|string $invoice_id,
        int|float|string $amount,
        string $payment_method,
        int $recorded_by,
        string $card_number = ''
    ): array {
        $invoice_id = (int) $invoice_id;
        $amount     = (float) $amount;

        try {
            db_begin();

            $invoice = db_fetch_one(
                'SELECT id, amount_paid, total_due FROM invoices '
                . 'WHERE id = :id AND tenant_id = :tenant_id LIMIT 1 FOR UPDATE',
                ['id' => $invoice_id, 'tenant_id' => $this->tenantId]
            );
            if ($invoice === null) {
                db_rollback();
                return ['error' => 'Invoice not found'];
            }

            $ref = 'PAY-' . date('YmdHis') . '-' . random_int(100, 999);

            db_execute(
                'INSERT INTO payments (tenant_id, invoice_id, amount, payment_method, reference_no, recorded_by) '
                . 'VALUES (:tenant_id, :invoice_id, :amount, :method, :ref, :user_id)',
                [
                    'tenant_id'  => $this->tenantId,
                    'invoice_id' => $invoice_id,
                    'amount'     => $amount,
                    'method'     => $payment_method,
                    'ref'        => $ref,
                    'user_id'    => $recorded_by,
                ]
            );

            $new_paid   = round((float) $invoice['amount_paid'] + $amount, 2);
            $new_status = ($new_paid >= (float) $invoice['total_due']) ? 'paid' : 'partial';

            db_execute(
                'UPDATE invoices SET amount_paid = :paid, status = :status, '
                . 'paid_at = ' . ($new_status === 'paid' ? 'NOW()' : 'NULL') . ' '
                . 'WHERE id = :id AND tenant_id = :tenant_id',
                [
                    'paid'      => $new_paid,
                    'status'    => $new_status,
                    'id'        => $invoice_id,
                    'tenant_id' => $this->tenantId,
                ]
            );

            db_commit();
        } catch (Throwable $e) {
            db_rollback();
            log_crm_event('error', 'Payment failed', ['invoice_id' => $invoice_id]);
            return ['error' => 'Failed to record payment'];
        }

        // PCI DSS: never log the card number (only whether one was supplied).
        log_crm_event('info', 'Payment recorded', [
            'invoice_id' => $invoice_id,
            'amount'     => $amount,
            'method'     => $payment_method,
            'card_given' => $card_number !== '',
        ]);

        // After COMMIT only: invalidate cached invoice lists and emit the event (no card/PII data).
        if ($this->useServices) {
            cache_bump_version($this->tenantId, 'invoices');
            rabbitmq_publish(QUEUE_PAYMENT_RECORDED, [
                'event'        => 'payment.recorded',
                'tenant_id'    => $this->tenantId,
                'invoice_id'   => $invoice_id,
                'reference_no' => $ref,
                'amount'       => $amount,
                'status'       => $new_status,
            ]);
        }

        return ['reference_no' => $ref, 'new_paid' => $new_paid, 'status' => $new_status];
    }

    /**
     * Count line items (null-safe: count(null) is a TypeError in PHP 8).
     *
     * @param array<mixed>|null $items
     */
    public function countBillableItems(?array $items = null): int
    {
        return count($items ?? []);
    }
}
