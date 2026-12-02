<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Unit tests for config/CircuitBreaker.php.
 *
 * No database, Redis or RabbitMQ needed: state lives in a throw-away temp directory and time
 * is controlled by an injected clock, so nothing sleeps. No PII.
 */
final class CircuitBreakerTest extends TestCase
{
    private string $dir;
    private int $now = 1_000_000;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../config/CircuitBreaker.php';
    }

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'medcare_cb_test_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    private function breaker(int $threshold = 3, int $openSeconds = 30, string $name = 'svc'): CircuitBreaker
    {
        return new CircuitBreaker($name, $threshold, $openSeconds, 60, $this->dir, true, fn (): int => $this->now);
    }

    private function failTimes(CircuitBreaker $cb, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            try {
                $cb->call(static function (): never {
                    throw new RuntimeException('boom');
                });
            } catch (RuntimeException) {
            }
        }
    }

    public function testStartsClosedAndPassesResultsThrough(): void
    {
        $cb = $this->breaker();

        $this->assertSame(CircuitBreaker::CLOSED, $cb->state());
        $this->assertSame(42, $cb->call(static fn (): int => 42));
    }

    public function testOpensAfterThresholdAndFailsFast(): void
    {
        $cb = $this->breaker(3);
        $this->failTimes($cb, 3);

        $this->assertSame(CircuitBreaker::OPEN, $cb->state());

        $called = false;
        try {
            $cb->call(static function () use (&$called): int {
                $called = true;
                return 1;
            });
            $this->fail('Expected CircuitOpenException');
        } catch (CircuitOpenException $e) {
            $this->assertSame('svc', $e->service);
            $this->assertGreaterThan(0, $e->retryAfter);
        }
        $this->assertFalse($called, 'Operation must not run while the circuit is open.');
    }

    public function testFallbackIsUsedWhenOpenAndOnFailure(): void
    {
        $cb = $this->breaker(1);

        $onFailure = $cb->call(static function (): never {
            throw new RuntimeException('boom');
        }, static fn (?Throwable $e): string => 'fallback:' . ($e === null ? 'open' : 'error'));
        $this->assertSame('fallback:error', $onFailure);

        $whenOpen = $cb->call(static fn (): string => 'live', static fn (?Throwable $e): string => 'fallback:' . ($e === null ? 'open' : 'error'));
        $this->assertSame('fallback:open', $whenOpen);
    }

    public function testSuccessResetsConsecutiveFailureCount(): void
    {
        $cb = $this->breaker(3);
        $this->failTimes($cb, 2);
        $cb->call(static fn (): bool => true);
        $this->failTimes($cb, 2);

        $this->assertSame(CircuitBreaker::CLOSED, $cb->state());
    }

    public function testHalfOpenProbeSuccessClosesCircuit(): void
    {
        $cb = $this->breaker(2, 30);
        $this->failTimes($cb, 2);
        $this->assertSame(CircuitBreaker::OPEN, $cb->state());

        $this->now += 31;
        $this->assertSame('ok', $cb->call(static fn (): string => 'ok'));
        $this->assertSame(CircuitBreaker::CLOSED, $cb->state());
    }

    public function testHalfOpenProbeFailureReopensCircuit(): void
    {
        $cb = $this->breaker(2, 30);
        $this->failTimes($cb, 2);

        $this->now += 31;
        $this->failTimes($cb, 1); // the probe fails

        $this->assertSame(CircuitBreaker::OPEN, $cb->state());
        $this->assertSame(30, $cb->retryAfter());
    }

    public function testOnlyOneProbeAtATimeWhenHalfOpen(): void
    {
        $cb = $this->breaker(1, 30);
        $this->failTimes($cb, 1);
        $this->now += 31;

        $this->assertTrue($cb->allowRequest(), 'first caller is the probe');
        $this->assertFalse($cb->allowRequest(), 'second caller must wait for the probe');
    }

    public function testRetriesCountAsOneFailure(): void
    {
        $cb = $this->breaker(2);
        $attempts = 0;

        try {
            $cb->call(static function () use (&$attempts): never {
                $attempts++;
                throw new RuntimeException('boom');
            }, null, 2, 0);
        } catch (RuntimeException) {
        }

        $this->assertSame(3, $attempts, '1 try + 2 retries');
        $this->assertSame(CircuitBreaker::CLOSED, $cb->state(), 'one logical failure < threshold of 2');
    }

    public function testStaleFailuresOutsideWindowAreForgotten(): void
    {
        $cb = $this->breaker(3);
        $this->failTimes($cb, 2);
        $this->now += 120; // beyond the 60s failure window
        $this->failTimes($cb, 1);

        $this->assertSame(CircuitBreaker::CLOSED, $cb->state());
    }

    public function testStateIsSharedBetweenInstancesAndIsolatedPerService(): void
    {
        $a = $this->breaker(1, 30, 'redis');
        $this->failTimes($a, 1);

        $this->assertSame(CircuitBreaker::OPEN, $this->breaker(1, 30, 'redis')->state());
        $this->assertSame(CircuitBreaker::CLOSED, $this->breaker(1, 30, 'rabbitmq')->state());
    }

    public function testStateFileContainsNoSensitiveData(): void
    {
        $cb = $this->breaker(1);
        $this->failTimes($cb, 1);

        $contents = (string) file_get_contents($this->dir . DIRECTORY_SEPARATOR . 'svc.json');
        $this->assertStringNotContainsString('boom', $contents, 'exception messages must not be persisted');
        $this->assertSame(
            ['state', 'failures', 'last_failure', 'opened_at', 'probe_at'],
            array_keys(json_decode($contents, true))
        );
    }

    public function testUnusableStorageFailsOpenForTraffic(): void
    {
        $blocker = tempnam(sys_get_temp_dir(), 'cb');
        $cb = new CircuitBreaker('svc', 1, 30, 60, $blocker . '/sub', true, fn (): int => $this->now); // parent is a file
        try {
            $this->failTimes($cb, 5);
            $this->assertTrue($cb->allowRequest(), 'must never block traffic because storage is broken');
        } finally {
            @unlink($blocker);
        }
    }

    public function testDisabledBreakerNeverOpens(): void
    {
        $cb = new CircuitBreaker('svc', 1, 30, 60, $this->dir, false, fn (): int => $this->now);
        $this->failTimes($cb, 5);

        $this->assertSame(CircuitBreaker::CLOSED, $cb->state());
    }
}
