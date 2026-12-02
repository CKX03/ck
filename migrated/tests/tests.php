<?php

declare(strict_types=1);

/**
 * Pre-launch test gate for MedCare CRM (PHP 8.3).
 *
 * Runs automatically before the app is started (composer "start" script) and can be run
 * manually (composer "test:preflight"). Stages, in order - the first failure aborts launch
 * with a non-zero exit code:
 *
 *   1. Environment  - PHP >= 8.3, required extensions (see composer.json "require").
 *   2. Connection   - ConnectionFactory::test() against the migrated schema.
 *   3. Suites       - BaselineInvoiceHelperTest, then PatientSearchRegressionTest (PHPUnit).
 *
 * Compliance (docs/architecture.md, CLAUDE.md): connects as a traineeXX user only (never root),
 * uses the migrated schema (never legacy), and prints no credentials, DSNs, national_id,
 * card data or other PII. PatientSearchRegressionTest rolls back its synthetic fixtures.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);

require_once $root . '/vendor/autoload.php';
if (!class_exists('ConnectionFactory', false)) {
    require_once $root . '/database/ConnectionFactory.php'; // fallback if autoload not yet dumped
}

/**
 * @param list<string> $lines
 */
function gate_fail(string $stage, array $lines): never
{
    fwrite(STDERR, "\n[FAIL] {$stage}\n");
    foreach ($lines as $line) {
        fwrite(STDERR, "       {$line}\n");
    }
    fwrite(STDERR, "\nLaunch blocked: pre-launch tests did not pass.\n");
    exit(1);
}

echo "MedCare CRM pre-launch tests\n";
echo str_repeat('=', 40) . "\n";

// ---- Stage 1: environment --------------------------------------------------
$composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
$problems = [];

if (version_compare(PHP_VERSION, '8.3.0', '<')) {
    $problems[] = 'PHP >= 8.3 required, running ' . PHP_VERSION . '.';
}
foreach (array_keys($composer['require'] ?? []) as $requirement) {
    if (str_starts_with($requirement, 'ext-') && !extension_loaded(substr($requirement, 4))) {
        $problems[] = "Missing PHP extension: {$requirement}.";
    }
}
if (!is_file($root . '/vendor/bin/phpunit') && !is_file($root . '/vendor/phpunit/phpunit/phpunit')) {
    $problems[] = 'PHPUnit not installed (run: composer install).';
}
if ($problems !== []) {
    gate_fail('1/3 Environment', $problems);
}
echo "[PASS] 1/3 Environment (PHP " . PHP_VERSION . ")\n";

// ---- Stage 2: database connection -----------------------------------------
$result = ConnectionFactory::test();
if (!$result['ok']) {
    gate_fail('2/3 Database connection', [$result['message']]);
}
if (str_contains(strtolower($result['database']), 'legacy')) {
    gate_fail('2/3 Database connection', ['Connected to a legacy schema; tests must use the migrated schema.']);
}
echo sprintf("[PASS] 2/3 Database connection (schema %s, server %s)\n", $result['database'], $result['server_version']);

// ---- Stage 3: PHPUnit suites ----------------------------------------------
// Run in a child process so PHPUnit's output/exit code are authoritative.
// Order matters: pure baseline first (no DB), then DB-backed regression tests.
$phpunit = is_file($root . '/vendor/phpunit/phpunit/phpunit')
    ? $root . '/vendor/phpunit/phpunit/phpunit'
    : $root . '/vendor/bin/phpunit';

$suites = [
    'CircuitBreakerTest'            => $root . '/tests/CircuitBreakerTest.php',
    'BaselineInvoiceHelperTest'     => $root . '/tests/BaselineInvoiceHelperTest.php',
    'PatientSearchRegressionTest'   => $root . '/tests/PatientSearchRegressionTest.php',
];

foreach ($suites as $name => $file) {
    echo "\n--- {$name} ---\n";

    $cmd = [
        PHP_BINARY,
        $phpunit,
        '--configuration', $root . '/phpunit.xml',
        '--no-progress',
        $file,
    ];

    $process = proc_open($cmd, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, $root);
    if (!is_resource($process)) {
        gate_fail('3/3 Test suites', ["Could not start PHPUnit for {$name}."]);
    }
    $exitCode = proc_close($process);

    if ($exitCode !== 0) {
        gate_fail('3/3 Test suites', ["{$name} failed (exit code {$exitCode})."]);
    }
}

echo "\n[PASS] 3/3 Test suites\n";
echo "All pre-launch tests passed. Safe to launch.\n";
exit(0);
