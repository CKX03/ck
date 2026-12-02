<?php
declare(strict_types=1);

/**
 * PatientManager (PHP 8.3 / PDO / MariaDB)
 *
 * Migration notes:
 *  - PHP 4-style constructor PatientManager() -> __construct() with promoted, readonly property.
 *  - `var` + undeclared dynamic property -> typed, declared properties ($lastQuery, PHP 8.2 safe).
 *  - each() loop (removed in 8.0) -> array_map().
 *  - mysql_* calls -> PDO prepared statements via db_* helpers (real prepares, no db_escape()).
 *  - MED-101 BUG 1 (cross-tenant leak): keyword OR-group is parenthesised and tenant_id is bound.
 *  - MED-101 BUG 2 (loose status comparison): strict string comparison retained;
 *    '' and '0' still mean "all statuses" (legacy contract preserved).
 *  - PII: the create-patient log entry no longer dumps the raw payload.
 *  - createPatient() validates required fields, lengths, gender ENUM and DOB in PHP because
 *    config/db.php uses a non-strict sql_mode; dob is NULL (not '0000-00-00') when omitted.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../config/redis.php';
require_once __DIR__ . '/../config/rabbitmq.php';

class PatientManager
{
    /** Last SQL text executed by searchPatients() (no parameter values). */
    private ?string $lastQuery = null;

    /**
     * The PDO connection is injected so callers (and tests) control the transaction.
     *
     * $useServices enables the Redis search cache and the RabbitMQ "patient created" event.
     * It defaults to false so unit/regression tests (which run inside rolled-back
     * transactions) always hit the database and never publish events.
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly int $tenantId,
        private readonly bool $useServices = false,
    ) {
    }

    public function getTenantId(): int
    {
        return $this->tenantId;
    }

    public function getLastQuery(): ?string
    {
        return $this->lastQuery;
    }

    /**
     * Search patients by keyword and optional status filter, strictly within the tenant.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchPatients(?string $keyword = '', ?string $status = ''): array
    {
        $keyword = trim($keyword ?? '');
        $status  = trim($status ?? '');

        $sql = 'SELECT id, tenant_id, mrn, first_name, last_name, dob, gender, phone, email, '
             . 'insurance_provider, status '
             . 'FROM patients WHERE tenant_id = :tenant_id';
        $params = [':tenant_id' => $this->tenantId];

        if ($keyword !== '') {
            // Parentheses keep the ORs inside the tenant scope (MED-101 fix).
            // LIKE wildcards in user input are escaped so "%" / "_" match literally.
            $like = '%' . addcslashes($keyword, '\\%_') . '%';
            $sql .= ' AND (first_name LIKE :kw_first OR last_name LIKE :kw_last OR mrn = :kw_mrn)';
            $params[':kw_first'] = $like;
            $params[':kw_last']  = $like;
            $params[':kw_mrn']   = $keyword;
        }

        // Strict comparison: '' and '0' mean "all statuses"; anything else filters.
        if ($status !== '' && $status !== '0') {
            $sql .= ' AND status = :status';
            $params[':status'] = $status;
        }

        $sql .= ' ORDER BY last_name ASC, first_name ASC';

        $this->lastQuery = $sql; // placeholders only; never contains user data

        $load = function () use ($sql, $params): array {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            return array_map(
                static function (array $patient): array {
                    $patient['full_name'] = $patient['first_name'] . ' ' . $patient['last_name'];
                    return $patient;
                },
                $rows
            );
        };

        if (!$this->useServices) {
            return $load();
        }

        // Redis: tenant-scoped key (keyword/status are hashed); falls back to $load() if Redis is down.
        return cache_remember(
            cache_key($this->tenantId, 'patients', 'search', $keyword, $status),
            CACHE_TTL_PATIENT_SEARCH,
            $load
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPatientById(int $patientId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM patients WHERE id = :id AND tenant_id = :tenant_id LIMIT 1'
        );
        $stmt->execute([':id' => $patientId, ':tenant_id' => $this->tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * @param array<string, mixed> $data Raw form input
     * @return array{id: int}|array{error: string}
     */
    public function createPatient(array $data): array
    {
        $field = static fn(string $key): string => is_scalar($data[$key] ?? null)
            ? sanitize_input((string) $data[$key])
            : '';

        $mrn        = $field('mrn');
        $firstName  = $field('first_name');
        $lastName   = $field('last_name');
        $dob        = $field('dob');
        $gender     = $field('gender');
        $nationalId = $field('national_id');
        $phone      = $field('phone');
        $email      = $field('email');
        $address    = $field('address');
        $insurance  = $field('insurance_provider');
        $policyNo   = $field('insurance_policy_no');

        if ($mrn === '' || $firstName === '' || $lastName === '') {
            return ['error' => 'MRN, first name and last name are required'];
        }
        if ($email !== '' && !validate_email_legacy($email)) {
            return ['error' => 'Invalid email format'];
        }
        if ($phone !== '' && !validate_phone_legacy($phone)) {
            return ['error' => 'Invalid phone format'];
        }

        // db.php runs with a non-strict sql_mode, so MariaDB would silently truncate
        // or coerce bad values. Validate against the schema limits here instead.
        $maxLengths = [
            'mrn' => [$mrn, 32], 'first_name' => [$firstName, 80], 'last_name' => [$lastName, 80],
            'national_id' => [$nationalId, 32], 'phone' => [$phone, 32], 'email' => [$email, 150],
            'insurance_provider' => [$insurance, 100], 'insurance_policy_no' => [$policyNo, 64],
        ];
        foreach ($maxLengths as $name => [$value, $max]) {
            if (mb_strlen($value, 'UTF-8') > $max) {
                return ['error' => "Field '{$name}' is too long"];
            }
        }

        $gender = $gender === '' ? 'O' : strtoupper($gender);
        if (!in_array($gender, ['M', 'F', 'O'], true)) {
            return ['error' => 'Invalid gender'];
        }

        // Target schema: dob DATE DEFAULT NULL (no more '0000-00-00' zero dates).
        $dobValue = null;
        if ($dob !== '') {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $dob);
            if ($parsed === false || $parsed->format('Y-m-d') !== $dob) {
                return ['error' => 'Invalid date of birth (use YYYY-MM-DD)'];
            }
            $dobValue = $dob;
        }

        // Optional columns are nullable: store NULL rather than empty strings.
        $orNull = static fn(string $v): ?string => $v === '' ? null : $v;

        try {
            $this->pdo->prepare(
                'INSERT INTO patients '
                . '(tenant_id, mrn, first_name, last_name, dob, gender, national_id, phone, email, '
                . 'address, insurance_provider, insurance_policy_no, status) '
                . 'VALUES (:tenant_id, :mrn, :first_name, :last_name, :dob, :gender, :national_id, :phone, '
                . ':email, :address, :insurance, :policy_no, :status)'
            )->execute(
                [
                    ':tenant_id'   => $this->tenantId,
                    ':mrn'         => $mrn,
                    ':first_name'  => $firstName,
                    ':last_name'   => $lastName,
                    ':dob'         => $dobValue,
                    ':gender'      => $gender,
                    ':national_id' => $orNull($nationalId),
                    ':phone'       => $orNull($phone),
                    ':email'       => $orNull($email),
                    ':address'     => $orNull($address),
                    ':insurance'   => $orNull($insurance),
                    ':policy_no'   => $orNull($policyNo),
                    ':status'      => 'active',
                ]
            );
        } catch (PDOException) {
            // Never leak driver details (may echo values) to the UI or logs.
            return ['error' => 'Failed to create patient'];
        }

        $newId = (int) $this->pdo->lastInsertId();

        // PII-safe: log identifiers only, never the raw payload (national_id, address, ...).
        log_crm_event('info', 'Patient created', [
            'patient_id' => $newId,
            'tenant_id'  => $this->tenantId,
        ]);

        if ($this->useServices) {
            cache_bump_version($this->tenantId, 'patients'); // invalidate this tenant's cached searches
            rabbitmq_publish(QUEUE_PATIENT_CREATED, [         // identifiers only, no PII
                'event'      => 'patient.created',
                'tenant_id'  => $this->tenantId,
                'patient_id' => $newId,
            ]);
        }

        return ['id' => $newId];
    }
}
