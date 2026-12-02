<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use PHPUnit\Framework\TestCase;

/**
 * What the docs say of a secret's value (1 Dec 2026): never that redu
 * keeps none, and where it is kept.
 */
final class SecretValueWordingTest extends TestCase
{
    /** A promise that redu keeps no secret value, in the forms the docs once had and others of the kind. */
    private const PROMISE = '/keeps no (secret )?values?\b|\bvalues? (is|are) never (stored|kept|written|saved)|never stores, logs|the platform keeps none|keeps no copy/i';
    private const KEPT = "it is written into the sandbox's saved state on the server it runs on, readable by the platform only, and removed when the sandbox is brought back";

    /** @return array<string, string> every source file and the README, with comment marks and line breaks read as one space */
    private static function texts(): array
    {
        $root = \dirname(__DIR__);
        $files = ['README.md'];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/src", \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $files[] = substr($f->getPathname(), \strlen($root) + 1);
        }
        $out = [];
        foreach ($files as $f) {
            $out[$f] = (string) preg_replace('/\s*\n\s*(\*\s*|\/\/\s*)?/', ' ', (string) file_get_contents("$root/$f"));
        }
        return $out;
    }

    public function testNoTextPromisesThatReduKeepsNoSecretValue(): void
    {
        // known positives: the sentences this replaced, and another promise of the same kind
        foreach (['values included (redu keeps no value, so a change sends them all', 'redu never stores, logs or answers a value',
            'the names and hosts only: a value is never kept or answered',
            'the whole list, values included, each time: the platform keeps no copy to send again'] as $old) {
            $this->assertMatchesRegularExpression(self::PROMISE, $old);
        }
        // and known negatives: what the docs say now, and a one-time token's, which is another matter
        foreach (['A value is never shown back', 'this client never shows one', 'its token is good for one session, and redu keeps none for later'] as $now) {
            $this->assertDoesNotMatchRegularExpression(self::PROMISE, $now);
        }
        $texts = self::texts();
        $this->assertGreaterThan(20, \count($texts));
        foreach ($texts as $f => $t) {
            $this->assertDoesNotMatchRegularExpression(self::PROMISE, $t, $f);
        }
    }

    public function testTheReadmeTheCreateAndSecretInputSayWhereAValueIsKept(): void
    {
        $t = self::texts();
        foreach (['README.md', 'src/Sandboxes.php', 'src/SecretInput.php'] as $f) {
            $this->assertStringContainsString(self::KEPT, $t[$f], $f);
            $this->assertStringContainsString("in the sandbox's own memory", $t[$f], $f);
        }
        $this->assertStringContainsString('A value is never shown back', $t['README.md']);
    }
}
