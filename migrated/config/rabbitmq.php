<?php
declare(strict_types=1);

/**
 * RabbitMQ queue layer (php-amqplib - installed by Composer).
 *
 * Settings (env / .env, all optional):
 *   RABBITMQ_ENABLED   true|false   (default true)
 *   RABBITMQ_HOST      default 127.0.0.1   (Docker: "rabbitmq")
 *   RABBITMQ_PORT      default 5672
 *   RABBITMQ_USER      default guest       (guest only works from localhost; set a real user otherwise)
 *   RABBITMQ_PASSWORD  default guest
 *   RABBITMQ_VHOST     default /
 *
 * Design rules (CLAUDE.md / docs/architecture.md):
 *  - Messages carry identifiers only (tenant_id, patient_id, invoice_id, reference_no,
 *    amount, status). Never national_id, card numbers, names, email, phone or notes.
 *  - Publish AFTER the database transaction commits, so no event describes a rolled-back write.
 *  - Fail-open: if RabbitMQ is disabled/unreachable/not installed, publishing returns false
 *    and the business operation still succeeds.
 *  - Queues are durable and messages persistent, so events survive a broker restart.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/CircuitBreaker.php';

$__autoload = __DIR__ . '/../vendor/autoload.php';
if (is_file($__autoload)) {
    require_once $__autoload;
}
unset($__autoload);

use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;

define('RABBITMQ_ENABLED', filter_var(env_string('RABBITMQ_ENABLED', 'true'), FILTER_VALIDATE_BOOLEAN));
define('RABBITMQ_HOST', env_string('RABBITMQ_HOST', '127.0.0.1'));
define('RABBITMQ_PORT', (int) env_string('RABBITMQ_PORT', '5672'));
define('RABBITMQ_USER', env_string('RABBITMQ_USER', 'guest'));
define('RABBITMQ_PASSWORD', env_string('RABBITMQ_PASSWORD', 'guest'));
define('RABBITMQ_VHOST', env_string('RABBITMQ_VHOST', '/'));

define('QUEUE_PATIENT_CREATED', 'medcare.patient.created');
define('QUEUE_PAYMENT_RECORDED', 'medcare.payment.recorded');

/**
 * Open a new AMQP connection, or null if unavailable.
 */
function rabbitmq_open(float $readWriteTimeout = 3.0, int $heartbeat = 0): ?AMQPStreamConnection
{
    if (!RABBITMQ_ENABLED || !class_exists(AMQPStreamConnection::class)) {
        return null;
    }

    try {
        return new AMQPStreamConnection(
            RABBITMQ_HOST,
            RABBITMQ_PORT,
            RABBITMQ_USER,
            RABBITMQ_PASSWORD,
            RABBITMQ_VHOST,
            false,              // insist
            'AMQPLAIN',
            null,
            'en_US',
            3.0,                // connection timeout
            $readWriteTimeout,
            null,
            false,              // keepalive
            $heartbeat
        );
    } catch (Throwable $e) {
        error_log('[RABBITMQ] unavailable: ' . get_class($e)); // class only: message may echo host/credentials
        return null;
    }
}

/**
 * Publish an event to a durable queue. Returns true when the broker accepted it.
 *
 * @param array<string, scalar|null> $payload Identifiers only - see header.
 */
function rabbitmq_publish(string $queue, array $payload): bool
{
    static $failed = false;

    if ($failed) {
        return false; // broker already known to be down in this request
    }

    // Circuit breaker: while the broker is known to be down, don't pay the connect timeout on
    // every request; one probe is retried after the cool-down. Publishing stays best-effort.
    $breaker = CircuitBreaker::for('rabbitmq', 3, 30);
    if (!$breaker->allowRequest()) {
        $failed = true;
        return false;
    }

    $connection = rabbitmq_open();
    if ($connection === null) {
        $failed = true;
        $breaker->recordFailure();
        return false;
    }

    try {
        $channel = $connection->channel();
        $channel->queue_declare($queue, false, true, false, false); // durable

        $payload['occurred_at'] = gmdate('c');
        $message = new AMQPMessage(
            json_encode($payload, JSON_THROW_ON_ERROR),
            ['content_type' => 'application/json', 'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT]
        );
        $channel->basic_publish($message, '', $queue);

        $channel->close();
        $connection->close();
        $breaker->recordSuccess();
        return true;
    } catch (Throwable $e) {
        $failed = true;
        $breaker->recordFailure();
        error_log('[RABBITMQ] publish failed: ' . get_class($e));
        return false;
    }
}

/**
 * Blocking consumer loop (used by workers/queue_worker.php). Acks on success; on handler
 * failure the message is rejected without requeue so one poison message cannot loop forever.
 *
 * @param callable(array<string, mixed>): void $handler
 */
function rabbitmq_consume(string $queue, callable $handler): void
{
    $connection = rabbitmq_open(readWriteTimeout: 90.0, heartbeat: 30);
    if ($connection === null) {
        throw new RuntimeException('RabbitMQ is unavailable (disabled, unreachable or php-amqplib not installed).');
    }

    $channel = $connection->channel();
    $channel->queue_declare($queue, false, true, false, false);
    $channel->basic_qos(0, 1, false); // one unacked message at a time

    $channel->basic_consume($queue, '', false, false, false, false, static function (AMQPMessage $msg) use ($handler): void {
        try {
            $data = json_decode($msg->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $handler(is_array($data) ? $data : []);
            $msg->ack();
        } catch (Throwable $e) {
            error_log('[RABBITMQ] handler failed: ' . get_class($e)); // never log the body
            $msg->nack(false);
        }
    });

    while ($channel->is_consuming()) {
        try {
            $channel->wait(null, false, 60);
        } catch (AMQPTimeoutException) {
            // idle: keep waiting
        }
    }

    $channel->close();
    $connection->close();
}
