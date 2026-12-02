<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use Redu\Sandbox\Tests\Fake\FakeRedu;
use Redu\Sandbox\Tests\Support\ReduTestCase;

/**
 * Every ```php block of README.md, parsed, and then run in order in one scope against the fake redu, with
 * REDU_API_KEY and REDU_API_BASE pointing at it. This also takes the client's real network path.
 */
final class ReadmeTest extends ReduTestCase
{
    /** @return list<string> */
    private static function blocks(): array
    {
        $text = (string) file_get_contents(\dirname(__DIR__) . '/README.md');
        preg_match_all('/^```php\n(.*?)^```/ms', $text, $m);
        return $m[1];
    }

    public function testTheReadmeHasPhpExamples(): void
    {
        // a known positive: a pattern that matched nothing would make the tests below pass on no examples
        $this->assertGreaterThanOrEqual(12, \count(self::blocks()));
    }

    public function testEveryBlockParses(): void
    {
        foreach (self::blocks() as $i => $b) {
            try {
                token_get_all("<?php\n" . $b, TOKEN_PARSE);
            } catch (\ParseError $e) {
                $this->fail("README.md block $i does not parse: " . $e->getMessage());
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testEveryBlockRunsAgainstTheFake(): void
    {
        $old = ['REDU_API_KEY' => getenv('REDU_API_KEY'), 'REDU_API_BASE' => getenv('REDU_API_BASE'), 'OPENAI_API_KEY' => getenv('OPENAI_API_KEY')];
        putenv('REDU_API_KEY=' . FakeRedu::KEY_OK);
        putenv('REDU_API_BASE=' . $this->fake->url);
        $secretValue = 'sk-readme-0123456789-never-printed';
        putenv('OPENAI_API_KEY=' . $secretValue);
        // the API of 27 Nov 2026: the platform offers sessions through its websocket (terminals, SSH), a build is done
        // once it is read, and one sandbox of the account has ended
        $this->fake->set(['streams' => true, 'buildFinishesOnRead' => true]);
        $this->fake->addEnded(['end_reason' => 'expired']);
        // 1 Dec 2026: and with no longest life, so sandboxes with no end for an account with a card, as this one has
        $this->fake->set(['maxLifetimeDays' => 0]);
        $audit = json_decode((string) file_get_contents(__DIR__ . '/fixtures/audit-chain.json'), true, 512, JSON_THROW_ON_ERROR);
        $seed = $audit['records'];
        $seed[12] = $audit['withheld_13'];
        $this->fake->set(['auditSeed' => $seed]);
        $file = tempnam(sys_get_temp_dir(), 'redu-readme-');
        file_put_contents($file, "<?php\n" . implode("\n", self::blocks()));
        ob_start();
        try {
            (static function (string $file): void {
                $mySignIn = null;
                require $file;
            })($file);
        } finally {
            $out = (string) ob_get_clean();
            unlink($file);
            foreach ($old as $k => $v) {
                putenv($v === false ? $k : "$k=$v");
            }
        }
        foreach (['0 ran: node -v', 'https://', "none ended\n", 'wss://streams.example.test/v1/sessions/', 'fake.terminal.v1', 'running disk', 'ran: npm run build', "print('hi')",
            '404 No such sandbox in your account.', 'after-build available 1234567890', 'from ', ' forked from ',
            'deny 2 rules', 'read again later from 0', '2 vCPUs, 2048 MB', '2 to 4 vCPUs, GBP 0.2 an hour busy',
            '14 records checked, 1 withheld, 1 commands', "/work attached\n", '3 hosts, 0 connections closed',
            "1 to 4 vCPUs, up to 8192 MB\ninside\n", "idle pause none to 300\n", ' expired 0.01', 'built my-python done',
            "OPENAI_API_KEY for api.openai.com\n", 'running SHA256:', 'ssh session wss://', ' snapshots at most',
            "timeout_s at most 31536000, no end: true\nno end NULL NULL\n"] as $want) {
            $this->assertStringContainsString($want, $out);
        }
        // 1 Dec 2026: a sandbox with no end was made and deleted, and the free sandbox's month was read
        $this->assertMatchesRegularExpression('/^free sandbox true 50 hours left until \d{4}-\d{2}-01T00:00:00\.000Z$/m', $out);
        $noEnd = array_filter($this->requestsTo('POST', '/^\/v1\/sandboxes$/'), static fn (array $r): bool => (json_decode($r['body'], true)['timeout_s'] ?? null) === 0);
        $this->assertCount(1, $noEnd);
        // a secret's value is sent, and never printed
        $this->assertStringNotContainsString($secretValue, $out);
        $sent = [];
        foreach ($this->requestsTo('POST', '/^\/v1\/sandboxes$/') as $r) {
            $sent = [...$sent, ...(json_decode($r['body'], true)['secrets'] ?? [])];
        }
        $this->assertSame([['name' => 'OPENAI_API_KEY', 'value' => $secretValue, 'hosts' => ['api.openai.com']]], $sent);
        $seen = array_map(
            static fn (array $r): string => $r['method'] . ' ' . preg_replace(['/' . FakeRedu::UUID . '/', '/\/dns\/\d+$/'], ['{id}', '/dns/{dns_id}'], $r['path']),
            $this->fake->seen(),
        );
        foreach ([
            'POST /v1/sandboxes', 'POST /v1/sandboxes/{id}/exec', 'DELETE /v1/sandboxes/{id}', 'POST /v1/sandboxes/{id}/dns',
            'DELETE /v1/sandboxes/{id}/dns/{dns_id}', 'POST /v1/sandboxes/{id}/terminal', 'DELETE /v1/sandboxes/{id}/terminal',
            'GET /v1/sandboxes/{id}', 'GET /v1/capabilities', 'POST /v1/sandboxes/{id}/extend', 'POST /v1/sandboxes/{id}/pause',
            'POST /v1/sandboxes/{id}/suspend', 'POST /v1/sandboxes/{id}/resume', 'PUT /v1/sandboxes/{id}/files',
            'GET /v1/sandboxes/{id}/files', 'POST /v1/sandboxes/{id}/commands', 'GET /v1/sandboxes/{id}/commands/{id}',
            'DELETE /v1/sandboxes/{id}/commands/{id}', 'POST /v1/sandboxes/{id}/snapshots', 'GET /v1/sandboxes/snapshots',
            'DELETE /v1/sandboxes/snapshots/{id}', 'POST /v1/sandboxes/{id}/fork', 'GET /v1/sandboxes/{id}/egress/log',
            'POST /v1/sandboxes/{id}/resize', 'GET /v1/sandboxes/{id}/audit', 'PUT /v1/sandboxes/{id}/egress',
            'GET /v1/sandboxes/{id}/lifecycle', 'PUT /v1/sandboxes/{id}/lifecycle', 'GET /v1/sandboxes/limits', 'GET /v1/sandboxes',
            'POST /v1/sandboxes/templates/builds', 'GET /v1/sandboxes/templates/builds/{id}', 'DELETE /v1/sandboxes/templates/{id}',
            'PUT /v1/sandboxes/{id}/secrets', 'DELETE /v1/sandboxes/{id}/secrets', 'POST /v1/sandboxes/{id}/ssh/keys',
            'POST /v1/sandboxes/{id}/ssh', 'DELETE /v1/sandboxes/{id}/ssh/keys',
        ] as $route) {
            $this->assertContains($route, $seen, "the README never calls $route");
        }
    }
}
