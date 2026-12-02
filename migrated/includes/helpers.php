<?php
declare(strict_types=1);

/**
 * Utility Functions (PHP 8.3)
 * Migrated from PHP 5.x legacy helpers.
 */

require_once __DIR__ . '/../config/config.php';

/**
 * Input sanitizer. get_magic_quotes_gpc() was removed in PHP 8.0 (always false since 5.4),
 * so the stripslashes branch is dropped.
 */
function sanitize_input(string $value): string
{
    return trim($value);
}

/**
 * Validate email. eregi() was removed in PHP 7.0 -> preg_match() with /i.
 */
function validate_email_legacy(string $email): bool
{
    return preg_match('/^[a-z0-9._-]+@[a-z0-9.-]+\.[a-z]{2,6}$/i', $email) === 1;
}

/**
 * Validate phone number. ereg() was removed in PHP 7.0 -> preg_match().
 */
function validate_phone_legacy(string $phone): bool
{
    return preg_match('/^\+?[0-9\-]{7,18}$/', $phone) === 1;
}

/**
 * Parse comma-separated tags. split() was removed in PHP 7.0 -> explode().
 *
 * @return string[]
 */
function parse_tags_legacy(?string $tag_string): array
{
    if ($tag_string === null || $tag_string === '' || $tag_string === '0') {
        return [];
    }
    return explode(',', $tag_string);
}

/**
 * Format tags list. implode() legacy argument order (array, glue) was removed in PHP 8.0.
 *
 * @param string[] $tags
 */
function format_tags_legacy(array $tags): string
{
    return implode(', ', $tags);
}

/**
 * Calculate invoice totals.
 *
 * Math and business logic are intentionally unchanged from the legacy version
 * (see Ticket MED-103 for the known tax/insurance ordering issue).
 *
 * PHP 8.0 deprecation fix: the legacy signature declared an optional parameter
 * ($discount_percent = 0) before a required one ($subtotal), which made the default
 * unusable. It is now an explicit required parameter in the same position, so every
 * existing call site keeps working unchanged.
 *
 * @return array{subtotal: float, discount_amount: float, insurance_coverage: float, tax_amount: float, total_due: float}
 */
function calculate_invoice_total(
    float $discount_percent,
    float $subtotal,
    float $insurance_coverage = 0.0,
    float $tax_rate = TAX_RATE
): array {
    $discount_amount = $subtotal * ($discount_percent / 100);
    $after_discount  = $subtotal - $discount_amount;
    $tax_amount      = round($after_discount * $tax_rate, 2);
    $total_due       = round($after_discount - $insurance_coverage + $tax_amount, 2);

    return [
        'subtotal'           => round($subtotal, 2),
        'discount_amount'    => round($discount_amount, 2),
        'insurance_coverage' => round($insurance_coverage, 2),
        'tax_amount'         => $tax_amount,
        'total_due'          => $total_due,
    ];
}

/**
 * Encrypt sensitive patient note. The mcrypt extension was removed in PHP 7.2 -> OpenSSL.
 * Uses AES-256-GCM with a random IV; output is base64(iv . tag . ciphertext).
 * NOTE: not compatible with ciphertext produced by the old mcrypt/base64 code.
 */
function encrypt_note_legacy(string $plaintext): string
{
    $key    = hash('sha256', LEGACY_CRYPTO_KEY, true);
    $iv     = random_bytes(12);
    $tag    = '';
    $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);

    if ($cipher === false) {
        // The legacy base64 "fallback" stored plaintext; fail closed instead.
        throw new RuntimeException('Unable to encrypt note.');
    }

    return base64_encode($iv . $tag . $cipher);
}

/**
 * Application logger.
 * PCI DSS / PII HAZARD (Module 2): still logs raw context arrays without redacting
 * national_id, card_number, or clinical notes. Left unchanged here (not a syntax issue).
 *
 * @param array<string, mixed> $context
 */
function log_crm_event(string $level, string $message, array $context = []): void
{
    $timestamp = date('Y-m-d H:i:s');
    $line = sprintf("[%s] [%s] %s %s\n", $timestamp, strtoupper($level), $message, json_encode($context));
    @file_put_contents(LOG_FILE, $line, FILE_APPEND);
}
