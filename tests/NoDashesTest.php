<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use PHPUnit\Framework\TestCase;

/**
 * No em dash or en dash in any file of this repo (the rule of every redu repo, as redu-sandbox-sdk-go
 * no_dashes_test.go checks it).
 */
final class NoDashesTest extends TestCase
{
    /** The en dash (U+2013) and the em dash (U+2014), built from their code points so that this file holds neither. */
    private static function dashes(): array
    {
        return ["\u{2013}", "\u{2014}"];
    }

    private static function hasDash(string $text): bool
    {
        foreach (self::dashes() as $d) {
            if (str_contains($text, $d)) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> every file of the repo except git's own and the installed dependencies */
    private static function repoFiles(): array
    {
        $root = \dirname(__DIR__);
        $out = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                static fn (\SplFileInfo $f): bool => !($f->isDir() && \in_array($f->getFilename(), ['.git', 'vendor'], true)),
            ),
        );
        foreach ($it as $f) {
            if ($f->isFile()) {
                $out[] = substr($f->getPathname(), \strlen($root) + 1);
            }
        }
        sort($out);
        return $out;
    }

    public function testNoDashesInTheRepo(): void
    {
        $root = \dirname(__DIR__);
        $found = array_values(array_filter(self::repoFiles(), static fn (string $p): bool => self::hasDash((string) file_get_contents("$root/$p"))));
        $this->assertSame([], $found, 'an em dash or en dash in these files');
    }

    public function testTheCheckFindsADashAndTheWalkFindsTheFiles(): void
    {
        // a known positive, so a check that matches nothing cannot pass
        $this->assertTrue(self::hasDash('a ' . "\u{2014}" . ' b'));
        $this->assertTrue(self::hasDash("\u{2013}"));
        $this->assertFalse(self::hasDash('a - b'));
        $files = self::repoFiles();
        foreach (['README.md', 'composer.json', '.gitignore', 'phpunit.xml.dist', 'src/Sandboxes.php', 'tests/Fake/router.php'] as $want) {
            $this->assertContains($want, $files, "the walk missed $want");
        }
    }
}
