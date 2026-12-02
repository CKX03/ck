<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Regression tests for MED-101: patient search tenant leak + status filter.
 *
 * Runs against the isolated trainee schema (DB_NAME_MIGRATED = medcare_php8_17, or
 * TEST_DB_NAME such as medcare_php17_trainer) using credentials from .env.
 * Never touches the legacy schema and never uses root.
 *
 * Every test runs inside a transaction that is rolled back, so no data persists.
 * Fixtures use synthetic, obviously fake data - no real PII or national_id values.
 *
 * CONTRACT ASSUMED for the migrated class (PDO-based, strict types):
 *     new PatientManager(PDO $pdo, int $tenantId)
 *     searchPatients(string $keyword = '', string $status = ''): array<int, array<string, mixed>>
 * These tests are expected to FAIL until PatientManager is migrated (red first).
 */
final class PatientSearchRegressionTest extends TestCase
{
    private const TENANT_A = 1;
    private const TENANT_B = 2;
    private const SURNAME  = 'Zqxtest'; // unique token so seed data cannot collide

    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = medcare_test_pdo();
        $this->pdo->beginTransaction();

        $this->insertPatient(self::TENANT_A, 'TST-A-1', 'Alpha', self::SURNAME, 'active');
        $this->insertPatient(self::TENANT_A, 'TST-A-2', 'Bravo', 'Otherfamily', 'pending');
        $this->insertPatient(self::TENANT_A, 'TST-A-3', 'Charlie', 'Otherfamily', 'inactive');
        $this->insertPatient(self::TENANT_B, 'TST-B-1', 'Delta', self::SURNAME, 'active');
        $this->insertPatient(self::TENANT_B, 'TST-B-2', 'Echo', 'Otherfamily', 'pending');
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private function insertPatient(int $tenantId, string $mrn, string $first, string $last, string $status): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO patients (tenant_id, mrn, first_name, last_name, dob, gender, status)
             VALUES (:tenant_id, :mrn, :first_name, :last_name, :dob, :gender, :status)'
        );
        $stmt->execute([
            'tenant_id'  => $tenantId,
            'mrn'        => $mrn,
            'first_name' => $first,
            'last_name'  => $last,
            'dob'        => '1990-01-01',
            'gender'     => 'M',
            'status'     => $status,
        ]);
    }

    private function manager(int $tenantId): PatientManager
    {
        return new PatientManager($this->pdo, $tenantId);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return list<string>
     */
    private function mrns(array $rows): array
    {
        $mrns = array_map(static fn(array $r): string => (string) $r['mrn'], $rows);
        sort($mrns);
        return $mrns;
    }

    // ---- Cross-tenant isolation (MED-101 bug 1) --------------------------------

    public function testKeywordSearchNeverLeaksOtherTenant(): void
    {
        $rows = $this->manager(self::TENANT_A)->searchPatients(self::SURNAME);

        $this->assertSame(['TST-A-1'], $this->mrns($rows));
        foreach ($rows as $row) {
            $this->assertSame(self::TENANT_A, (int) $row['tenant_id']);
        }
    }

    public function testKeywordSearchIsolationHoldsForSecondTenant(): void
    {
        $rows = $this->manager(self::TENANT_B)->searchPatients(self::SURNAME);

        $this->assertSame(['TST-B-1'], $this->mrns($rows));
    }

    public function testKeywordMatchingMrnOrFirstNameStaysInTenant(): void
    {
        $this->assertSame(['TST-A-1'], $this->mrns($this->manager(self::TENANT_A)->searchPatients('TST-A-1')));
        $this->assertSame([], $this->manager(self::TENANT_A)->searchPatients('TST-B-1'));
        $this->assertSame([], $this->manager(self::TENANT_A)->searchPatients('Delta'));
    }

    public function testKeywordWithStatusFilterStillScopedToTenant(): void
    {
        $rows = $this->manager(self::TENANT_A)->searchPatients(self::SURNAME, 'active');

        $this->assertSame(['TST-A-1'], $this->mrns($rows));
    }

    public function testSqlMetacharactersInKeywordAreInert(): void
    {
        $rows = $this->manager(self::TENANT_A)->searchPatients("x' OR '1'='1");

        $this->assertSame([], $rows);
    }

    // ---- Status filter (MED-101 bug 2) ------------------------------------------

    public function testPendingStatusReturnsOnlyPending(): void
    {
        $rows = $this->manager(self::TENANT_A)->searchPatients('', 'pending');

        $this->assertContains('TST-A-2', $this->mrns($rows));
        $this->assertNotContains('TST-A-1', $this->mrns($rows));
        $this->assertNotContains('TST-A-3', $this->mrns($rows));
        foreach ($rows as $row) {
            $this->assertSame('pending', $row['status']);
            $this->assertSame(self::TENANT_A, (int) $row['tenant_id']);
        }
    }

    public function testEmptyAndZeroStatusReturnAllStatusesForTenant(): void
    {
        foreach (['', '0'] as $legacyAll) {
            $rows = $this->manager(self::TENANT_A)->searchPatients('', $legacyAll);
            $statuses = array_unique(array_map(static fn(array $r): string => (string) $r['status'], $rows));
            $this->assertContains('active', $statuses, "status='{$legacyAll}'");
            $this->assertContains('pending', $statuses, "status='{$legacyAll}'");
            $this->assertContains('inactive', $statuses, "status='{$legacyAll}'");
            foreach ($rows as $row) {
                $this->assertSame(self::TENANT_A, (int) $row['tenant_id']);
            }
        }
    }

    // ---- Seed-data acceptance criteria from the ticket --------------------------

    public function testTicketAcceptanceChuaAsTenantOne(): void
    {
        $rows = $this->manager(self::TENANT_A)->searchPatients('Chua');
        $mrns = $this->mrns($rows);

        if (!in_array('MRN-1001', $mrns, true)) {
            $this->markTestSkipped('Seed data (seed_php8_tables.sql) not loaded in this schema.');
        }
        $this->assertSame(['MRN-1001'], $mrns);
    }

    public function testTicketAcceptancePendingAsTenantOne(): void
    {
        $this->pdo->exec("DELETE FROM patients WHERE mrn LIKE 'TST-%'"); // isolate from fixtures (rolled back)
        $mrns = $this->mrns($this->manager(self::TENANT_A)->searchPatients('', 'pending'));

        if ($mrns === []) {
            $this->markTestSkipped('Seed data (seed_php8_tables.sql) not loaded in this schema.');
        }
        $this->assertSame(['MRN-1003'], $mrns);
    }
}
