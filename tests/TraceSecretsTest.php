<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use Redu\Sandbox\Client;
use Redu\Sandbox\ReduException;
use Redu\Sandbox\Tests\Support\ReduTestCase;

/**
 * What an error tracker records of a thrown exception: each frame's arguments (getTrace()), for the exception and
 * every previous one. PHP keeps them unless zend.exception_ignore_args is On (php.ini-production turns it on;
 * php.ini-development and an image without a php.ini leave it off), so a secret passed as an argument to a frame on
 * the stack when an exception is made ends up in the tracker. #[\SensitiveParameter] keeps it out.
 */
final class TraceSecretsTest extends ReduTestCase
{
    private string|false $ignoreArgs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ignoreArgs = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        if ($this->ignoreArgs !== false) {
            ini_set('zend.exception_ignore_args', $this->ignoreArgs);
        }
        parent::tearDown();
    }

    /**
     * The arguments of the client's own frames (class Redu\\Sandbox\\..., not the tests'), of $e and of each previous
     * exception, as print_r and var_export show them.
     */
    private static function traces(\Throwable $e): string
    {
        $out = '';
        for ($t = $e; $t !== null; $t = $t->getPrevious()) {
            foreach ($t->getTrace() as $f) {
                $class = $f['class'] ?? '';
                if (str_starts_with($class, 'Redu\\Sandbox\\') && !str_starts_with($class, 'Redu\\Sandbox\\Tests\\')) {
                    $out .= $class . '::' . $f['function'] . ' ' . print_r($f['args'] ?? [], true) . var_export($f['args'] ?? [], true);
                }
            }
        }
        return $out;
    }

    private function assertNotInTrace(string $secret, \Throwable $e): void
    {
        $this->assertFalse(str_contains(self::traces($e), $secret), 'the secret is in the arguments of a frame of the trace');
    }

    public function testTheTraceCarriesArgumentsHere(): void
    {
        // a known positive: without it, the tests below would pass on a trace that holds no arguments at all
        $e = $this->refusal(fn () => $this->client()->sandboxes->get('a-visible-argument'));
        $this->assertStringContainsString('a-visible-argument', self::traces($e));
    }

    public function testTheApiKeyIsNotInTheTraceOfALostAnswer(): void
    {
        $key = str_repeat('ab', 32);
        // a port nothing listens on: the connection is refused
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($sock);
        $addr = stream_socket_get_name($sock, false);
        fclose($sock);
        $c = new Client(apiKey: $key, baseUrl: 'http://' . $addr, pollInterval: 0.001, requestTimeout: 5.0);
        $e = $this->refusal(fn () => $c->sandboxes->get('sb-1'));
        $this->assertSame(ReduException::NETWORK_ERROR, $e->errorCode);
        $this->assertNotNull($e->getPrevious());
        $this->assertNotInTrace($key, $e);
    }

    public function testAnExecsStdinAndEnvAreNotInTheTraceOfItsError(): void
    {
        // exec() marks $stdin #[\SensitiveParameter]; the body it is sent in must keep it out of the trace as well, and
        // so must the environment, which is where a command's tokens go. Called here and not in a closure: a closure's
        // own captured values would show in the trace.
        $c = $this->client();
        try {
            $c->sandboxes->exec('00000000-0000-4000-8000-000000000000', 'cat', env: ['TOKEN' => 'env-secret-value'], stdin: 'stdin-secret-value');
            $this->fail('expected a ReduException');
        } catch (ReduException $e) {
        }
        $this->assertSame(404, $e->status);
        $this->assertNotInTrace('stdin-secret-value', $e);
        $this->assertNotInTrace('env-secret-value', $e);
    }

    /**
     * The arguments of every frame of $e and of each previous exception but the tests' own and PHPUnit's: an internal
     * function's frame too (json_encode has no class), which traces() leaves out.
     */
    private static function everyFrame(\Throwable $e): string
    {
        $out = '';
        for ($t = $e; $t !== null; $t = $t->getPrevious()) {
            foreach ($t->getTrace() as $f) {
                $class = $f['class'] ?? '';
                if (!str_starts_with($class, 'Redu\\Sandbox\\Tests\\') && !str_starts_with($class, 'PHPUnit\\')) {
                    $out .= $class . '::' . $f['function'] . ' ' . print_r($f['args'] ?? [], true);
                }
            }
        }
        return $out;
    }

    public function testABodyThatCannotBeSentAsJsonKeepsItsSecretsOutOfTheTrace(): void
    {
        // json_encode refuses a string that is not UTF-8 (JSON_THROW_ON_ERROR), and its exception is made while the
        // whole body, the environment and the stdin in it, is an argument of json_encode and of Json::encode. A fork's
        // env, a create's env and an exec's stdin each, called here and not in a closure (see above).
        $c = $this->client();
        $id = '00000000-0000-4000-8000-000000000000';
        $caught = [];
        try {
            $c->sandboxes->fork($id, env: ['TOKEN' => "fork-env-secret\xff"]);
        } catch (\JsonException $e) {
            $caught['fork-env-secret'] = $e;
        }
        try {
            $c->sandboxes->create('ubuntu-node', env: ['TOKEN' => "create-env-secret\xff"]);
        } catch (\JsonException $e) {
            $caught['create-env-secret'] = $e;
        }
        try {
            $c->sandboxes->exec($id, 'cat', stdin: "exec-stdin-secret\xff");
        } catch (\JsonException $e) {
            $caught['exec-stdin-secret'] = $e;
        }
        $this->assertSame(['fork-env-secret', 'create-env-secret', 'exec-stdin-secret'], array_keys($caught), 'each body is refused before it is sent');
        $this->assertSame([], $this->fake->seen(), 'nothing was sent');
        foreach ($caught as $secret => $e) {
            // a known positive: the trace holds arguments (the sandbox's id is one)
            $this->assertStringContainsString($secret === 'create-env-secret' ? 'ubuntu-node' : $id, self::everyFrame($e));
            $this->assertFalse(str_contains(self::everyFrame($e), $secret), "$secret is in the arguments of a frame of the trace");
        }
    }

    public function testASecretsValueAndARegistryPasswordAreNotInTheTraceOfAnError(): void
    {
        // a secret's value goes through setSecrets(), startSetSecrets(), the body and the transport; a registry password
        // through buildTemplate() and RegistryAuth::of(). Called here and not in a closure (see above).
        $c = $this->client();
        $id = '00000000-0000-4000-8000-000000000000';
        $caught = [];
        try {
            $c->sandboxes->setSecrets($id, [['name' => 'TOKEN', 'value' => 'set-secret-value', 'hosts' => ['api.example.com']]]);
        } catch (ReduException $e) {
            $caught['set-secret-value'] = $e;
        }
        try {
            $c->sandboxes->create('no-such-template', secrets: [new \Redu\Sandbox\SecretInput('TOKEN', 'create-secret-value', ['api.example.com'])]);
        } catch (ReduException $e) {
            $caught['create-secret-value'] = $e;
        }
        try {
            $c->sandboxes->setSecrets($id, [['name' => 'TOKEN', 'value' => 'refused-secret-value']]);
        } catch (\InvalidArgumentException $e) {
            $caught['refused-secret-value'] = $e;
        }
        try {
            $c->sandboxes->buildTemplate('x', 'python:3.12', memoryMb: 512, registryAuth: ['username' => 'u', 'password' => 'registry-password-value']);
        } catch (ReduException $e) {
            $caught['registry-password-value'] = $e;
        }
        try {
            $c->sandboxes->buildTemplate('x', 'python:3.12', registryAuth: ['username' => 'u', 'password' => 'refused-registry-password', 'extra' => 1]);
        } catch (\InvalidArgumentException $e) {
            $caught['refused-registry-password'] = $e;
        }
        $this->assertSame(['set-secret-value', 'create-secret-value', 'refused-secret-value', 'registry-password-value', 'refused-registry-password'], array_keys($caught));
        foreach ($caught as $secret => $e) {
            $this->assertStringContainsString($secret === 'create-secret-value' ? 'no-such-template' : ($secret === 'set-secret-value' || $secret === 'refused-secret-value' ? $id : 'python:3.12'), self::everyFrame($e), 'a known positive');
            $this->assertFalse(str_contains(self::everyFrame($e), $secret), "$secret is in the arguments of a frame of the trace");
            $this->assertFalse(str_contains($e->getMessage() . $e->getTraceAsString(), $secret), "$secret is in the message or the trace");
        }
    }

    public function testASessionTokenIsNotInTheTraceOfAnUnexpectedAnswer(): void
    {
        $this->fake->set(['streams' => true]);
        $this->fake->inject(['method' => 'POST', 'path' => '/\/ssh$/', 'respond' => ['status' => 200, 'body' => ['token' => 'tok-in-a-body']]]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->openSsh($this->fake->addSandbox()));
        $this->assertSame(ReduException::UNEXPECTED_ANSWER, $e->errorCode);
        $this->assertNotInTrace('tok-in-a-body', $e);
    }

    public function testATerminalPasswordIsNotInTheTraceOfAnUnexpectedAnswer(): void
    {
        $pw = 'secret-password-in-a-body';
        $this->fake->inject(['method' => 'POST', 'path' => '/\/terminal$/', 'respond' => ['status' => 201, 'body' => ['password' => $pw, 'username' => 'redu']]]);
        $e = $this->refusal(fn () => $this->client()->sandboxes->openTerminal($this->fake->addSandbox(['public' => true, 'name' => 'web'])));
        $this->assertSame(ReduException::UNEXPECTED_ANSWER, $e->errorCode);
        $this->assertNotInTrace($pw, $e);
    }
}
