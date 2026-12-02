<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Characterisation (baseline) tests for calculate_invoice_total() in includes/helpers.php.
 *
 * These pin the CURRENT legacy behaviour BEFORE any refactor, so the PHP 8.3 compatibility
 * fix (reordering the optional $discount_percent parameter) can be proven behaviour-neutral.
 * Ticket MED-103 (negative total_due guard / tax-vs-insurance order) is a separate,
 * later change: tests marked "KNOWN BUG" document today's behaviour and must be
 * updated deliberately when MED-103 is fixed.
 *
 * Pure arithmetic: no database, no PII.
 */
final class BaselineInvoiceHelperTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../includes/helpers.php';
    }

    /**
     * @return array<string, array{0: float, 1: float, 2: float, 3: array<string, float>}>
     */
    public static function invoiceCases(): array
    {
        return [
            'no discount, no insurance' => [0, 100.00, 0, [
                'subtotal' => 100.00, 'discount_amount' => 0.00, 'insurance_coverage' => 0.00,
                'tax_amount' => 9.00, 'total_due' => 109.00,
            ]],
            '10% discount' => [10, 200.00, 0, [
                'subtotal' => 200.00, 'discount_amount' => 20.00, 'insurance_coverage' => 0.00,
                'tax_amount' => 16.20, 'total_due' => 196.20,
            ]],
            '10% discount + insurance 50' => [10, 200.00, 50.00, [
                'subtotal' => 200.00, 'discount_amount' => 20.00, 'insurance_coverage' => 50.00,
                'tax_amount' => 16.20, 'total_due' => 146.20,
            ]],
            'rounding to 2dp' => [0, 33.33, 0, [
                'subtotal' => 33.33, 'discount_amount' => 0.00, 'insurance_coverage' => 0.00,
                'tax_amount' => 3.00, 'total_due' => 36.33,
            ]],
        ];
    }

    /**
     * @param array<string, float> $expected
     */
    #[DataProvider('invoiceCases')]
    public function testBaselineTotals(float $discount, float $subtotal, float $insurance, array $expected): void
    {
        $result = calculate_invoice_total($discount, $subtotal, $insurance);

        $this->assertSame(array_keys($expected), array_keys($result), 'Result shape changed.');
        foreach ($expected as $key => $value) {
            $this->assertEqualsWithDelta($value, $result[$key], 0.001, "Field {$key}");
        }
    }

    public function testCustomTaxRateIsHonoured(): void
    {
        $result = calculate_invoice_total(0, 100.00, 0, 0.0);

        $this->assertEqualsWithDelta(0.00, $result['tax_amount'], 0.001);
        $this->assertEqualsWithDelta(100.00, $result['total_due'], 0.001);
    }

    /**
     * KNOWN BUG (MED-103): tax is computed on the pre-insurance amount, and total_due
     * is not clamped at zero. This pins today's behaviour; flip the assertions when fixed.
     */
    public function testKnownBugNegativeTotalDueIsNotGuarded(): void
    {
        $result = calculate_invoice_total(0, 100.00, 200.00);

        $this->assertEqualsWithDelta(9.00, $result['tax_amount'], 0.001);
        $this->assertEqualsWithDelta(-91.00, $result['total_due'], 0.001);
    }
}
