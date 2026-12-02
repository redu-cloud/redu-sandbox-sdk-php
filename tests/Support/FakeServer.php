<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests\Support;

use Redu\Sandbox\Tests\Fake\FakeRedu;

/**
 * Starts the fake redu on PHP's built-in server (php -S 127.0.0.1:<free port>, tests/Fake/router.php) and lets a
 * test set its state up and read it back. One server serves the whole run; each test resets its state.
 */
final class FakeServer
{
    private static ?self $instance = null;

    /** @var resource */
    private $proc;
    private string $stateFile;
    public readonly string $url;

    private function __construct()
    {
        $dir = sys_get_temp_dir() . '/redu-sandbox-sdk-php-fake-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (!mkdir($dir, 0700) && !is_dir($dir)) {
            throw new \RuntimeException("cannot make $dir");
        }
        $this->stateFile = $dir . '/state.json';
        $this->write(FakeRedu::initialState());

        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($probe === false) {
            throw new \RuntimeException("no free port: $errstr");
        }
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        $this->url = "http://127.0.0.1:$port";

        $cmd = [PHP_BINARY, '-d', 'post_max_size=64M', '-d', 'memory_limit=256M', '-d', 'variables_order=EGPCS',
            '-S', "127.0.0.1:$port", __DIR__ . '/../Fake/router.php'];
        $env = ['FAKE_STATE' => $this->stateFile, 'PATH' => (string) getenv('PATH')];
        $log = $dir . '/server.log';
        $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null, $env);
        if (!\is_resource($proc)) {
            throw new \RuntimeException('php -S did not start');
        }
        $this->proc = $proc;
        $until = microtime(true) + 10;
        while (true) {
            $c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($c !== false) {
                fclose($c);
                break;
            }
            if (microtime(true) > $until) {
                throw new \RuntimeException('php -S did not answer: ' . @file_get_contents($log));
            }
            usleep(20_000);
        }
        register_shutdown_function(function (): void {
            proc_terminate($this->proc);
            proc_close($this->proc);
            @unlink($this->stateFile);
            @unlink($this->stateFile . '.lock');
            @unlink(\dirname($this->stateFile) . '/server.log');
            @rmdir(\dirname($this->stateFile));
        });
    }

    public static function get(): self
    {
        return self::$instance ??= new self();
    }

    public function reset(): void
    {
        $this->update(static function (array &$s): void {
            $s = FakeRedu::initialState();
        });
    }

    /** @param array<string, mixed> $s */
    private function write(array $s): void
    {
        file_put_contents($this->stateFile, json_encode($s, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }

    /**
     * Changes the state under the server's lock.
     *
     * @param callable(array<string, mixed>&): mixed $fn
     */
    public function update(callable $fn): mixed
    {
        $lock = fopen($this->stateFile . '.lock', 'c');
        flock($lock, LOCK_EX);
        try {
            $s = json_decode((string) file_get_contents($this->stateFile), true, 512, JSON_THROW_ON_ERROR);
            $out = $fn($s);
            $this->write($s);
            return $out;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array<string, mixed> */
    public function state(): array
    {
        return $this->update(static fn (array &$s): array => $s);
    }

    /** @param array<string, mixed> $sb */
    public function addSandbox(array $sb = [], string $project = 'p1'): string
    {
        return $this->update(static function (array &$s) use ($sb, $project): string {
            $f = new FakeRedu($s);
            $id = $f->addSandbox($project, $sb);
            $s = $f->s;
            return $id;
        });
    }

    /**
     * A snapshot of the project, available unless $snap says otherwise.
     *
     * @param array<string, mixed> $snap
     *
     * @return array<string, mixed> the snapshot as the API answers it
     */
    public function addSnapshot(array $snap = [], string $project = 'p1'): array
    {
        return $this->update(static function (array &$s) use ($snap, $project): array {
            $f = new FakeRedu($s);
            $out = $f->addSnapshot($project, $snap);
            $s = $f->s;
            return $out;
        });
    }

    /**
     * A sandbox of the project that ended $agoS seconds ago, as redu's record keeps it.
     *
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed> the ended sandbox as the API answers it
     */
    public function addEnded(array $extra = [], int $agoS = 60, string $project = 'p1'): array
    {
        return $this->update(static function (array &$s) use ($extra, $agoS, $project): array {
            $f = new FakeRedu($s);
            $out = $f->addEnded($project, $extra, $agoS);
            $s = $f->s;
            return $out;
        });
    }

    /**
     * A template build ends: done (with a template a create can use), failed, or registering.
     *
     * @return array<string, mixed> the build as the platform keeps it
     */
    public function finishBuild(string $buildId, string $status = 'done'): array
    {
        return $this->update(static function (array &$s) use ($buildId, $status): array {
            $f = new FakeRedu($s);
            $out = $f->finishBuild($buildId, $status);
            $s = $f->s;
            return $out;
        });
    }

    /**
     * Records of a sandbox's event log: a connection event as the API answers it, or an int, the seq of a record of
     * another kind (a command's), which the log route skips.
     *
     * @param int|array<string, mixed> ...$records
     */
    public function addEgressRecords(string $sandboxId, int|array ...$records): void
    {
        $this->update(static function (array &$s) use ($sandboxId, $records): void {
            $f = new FakeRedu($s);
            $f->addEgressRecords($sandboxId, ...$records);
            $s = $f->s;
        });
    }

    /**
     * Records of a sandbox's audit log, in order: a record's own text, or an array, a record withheld in its place.
     *
     * @param string|array<string, mixed> ...$records
     */
    public function addAuditRecords(string $sandboxId, string|array ...$records): void
    {
        $this->update(static function (array &$s) use ($sandboxId, $records): void {
            $f = new FakeRedu($s);
            $f->addAuditRecords($sandboxId, ...$records);
            $s = $f->s;
        });
    }

    /**
     * Places a one-off answer in front of the routes.
     *
     * @param array<string, mixed> $injection method, path (a regex), times, respond {status, body, contentType,
     *                                        headers}, after (the route runs, then respond replaces its answer),
     *                                        delayMs
     */
    public function inject(array $injection): void
    {
        $this->update(static function (array &$s) use ($injection): void {
            $s['injections'][] = $injection + ['times' => 1];
        });
    }

    /** @param array<string, mixed> $values merged into the state's top level */
    public function set(array $values): void
    {
        $this->update(static function (array &$s) use ($values): void {
            foreach ($values as $k => $v) {
                if (\is_array($v) && isset($s[$k]) && \is_array($s[$k]) && !array_is_list($v) && $k !== 'rows') {
                    $s[$k] = array_replace($s[$k], $v);
                } else {
                    $s[$k] = $v;
                }
            }
        });
    }

    /** @return list<array<string, mixed>> */
    public function seen(): array
    {
        return $this->state()['seen'];
    }
}
