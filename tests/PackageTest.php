<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use PHPUnit\Framework\TestCase;
use Redu\Sandbox\Client;

/**
 * The package is ready to publish: its metadata, its Apache-2.0 license and nothing that says otherwise, what its
 * archives carry, and every class loads from where Composer looks for it.
 */
final class PackageTest extends TestCase
{
    /** The Composer package: the Packagist vendor "redu" is someone else's, so the package is redu-cloud's. */
    private const PACKAGE = 'redu-cloud/sandbox-sdk';
    private const REPO = 'https://github.com/redu-cloud/redu-sandbox-sdk-php';

    /**
     * The words of another license, and the package's old name, each written in two parts so that this file holds none
     * of them whole and a search of the repository for them finds nothing.
     */
    private const NOT_APACHE = '/propri' . 'etary|UN' . 'LICENSED|License' . 'Ref/i';
    private const OLD_NAME = 'redu' . '/sandbox-sdk';
    /** Words that say the package is not out yet. */
    private const NOT_PUBLISHED = '/preview|unpublished|not published/i';

    /**
     * The standard Apache License 2.0 text (LICENSE-2.0.txt, whose SHA-256 this is), which LICENSE is with its appendix's
     * notice filled in: the one line that differs.
     */
    private const STANDARD_LICENSE_SHA256 = 'cfc7749b96f63bd31c3c42b5c471bf756814053e847c10f3eb003417bc523d30';

    /** @return array<string, mixed> */
    private static function composer(): array
    {
        return json_decode((string) file_get_contents(\dirname(__DIR__) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<string> every file of the repo but git's own and what Composer installs (vendor/, composer.lock) */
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
            $rel = substr($f->getPathname(), \strlen($root) + 1);
            if ($f->isFile() && $rel !== 'composer.lock') {
                $out[] = $rel;
            }
        }
        sort($out);
        return $out;
    }

    public function testComposerMetadata(): void
    {
        $c = self::composer();
        $this->assertSame(self::PACKAGE, $c['name']);
        $this->assertSame('library', $c['type']);
        $this->assertSame('>=8.2', $c['require']['php']);
        $this->assertArrayHasKey('ext-curl', $c['require']);
        $this->assertSame(['Redu\\Sandbox\\' => 'src/'], $c['autoload']['psr-4']);
        $this->assertArrayNotHasKey('version', $c, 'Packagist takes the version from the Git tag');
        $this->assertSame(1, preg_match('/^\d+\.\d+\.\d+$/', Client::VERSION));
        $this->assertSame('Apache-2.0', $c['license']);
        $this->assertSame('https://redu.cloud', $c['homepage']);
        $this->assertSame(self::REPO, $c['support']['source']);
        $this->assertSame('https://docs.redu.cloud/Services/sandboxes', $c['support']['docs']);
        $this->assertContains('sandbox', $c['keywords']);
        $this->assertNotEmpty($c['description']);
        $this->assertDoesNotMatchRegularExpression(self::NOT_PUBLISHED, $c['description']);
    }

    public function testTheLicenseIsTheStandardApacheTextWithRedusCopyrightLine(): void
    {
        $text = (string) file_get_contents(\dirname(__DIR__) . '/LICENSE');
        $notice = "   Copyright 2026 REDU CLOUD LTD\n";
        $this->assertSame(1, substr_count($text, $notice));
        $standard = str_replace($notice, "   Copyright [yyyy] [name of copyright owner]\n", $text);
        $this->assertSame(self::STANDARD_LICENSE_SHA256, hash('sha256', $standard));
        // the notice stands where the appendix puts it: after the appendix's own words, before the license's short form
        $appendix = strpos($text, 'APPENDIX: How to apply the Apache License to your work.');
        $at = strpos($text, 'Copyright 2026 REDU CLOUD LTD');
        $this->assertIsInt($appendix);
        $this->assertGreaterThan($appendix, $at);
        $this->assertLessThan(strrpos($text, 'Licensed under the Apache License'), $at);
    }

    public function testNothingSaysAnotherLicenseOrTheOldName(): void
    {
        // known positives, so a pattern that matches nothing cannot pass
        $this->assertMatchesRegularExpression(self::NOT_APACHE, '"license": "propri' . 'etary"');
        $this->assertMatchesRegularExpression(self::NOT_APACHE, 'License' . 'Ref-Propri' . 'etary');
        $this->assertDoesNotMatchRegularExpression(self::NOT_APACHE, 'the appropriateness of using the Work');
        $root = \dirname(__DIR__);
        $files = self::repoFiles();
        foreach (['LICENSE', 'README.md', 'composer.json', 'src/Sandboxes.php', 'tests/Fake/FakeRedu.php'] as $want) {
            $this->assertContains($want, $files, "the walk missed $want");
        }
        foreach ($files as $f) {
            $text = (string) file_get_contents("$root/$f");
            $this->assertDoesNotMatchRegularExpression(self::NOT_APACHE, $text, $f);
            $this->assertStringNotContainsString(self::OLD_NAME, $text, $f);
        }
    }

    public function testTheReadmeSaysHowToInstallItAndItsLicenseAndNothingShippedSaysItIsNotOut(): void
    {
        $root = \dirname(__DIR__);
        $readme = (string) file_get_contents("$root/README.md");
        $this->assertStringContainsString("```sh\ncomposer require " . self::PACKAGE . "\n```", $readme);
        $this->assertStringContainsString('Apache License 2.0 (`Apache-2.0`)', $readme);
        // a known positive: the README's old first lines
        $this->assertMatchesRegularExpression(self::NOT_PUBLISHED, 'Not published yet. Sandboxes are a preview.');
        $shipped = array_values(array_filter(self::repoFiles(), static fn (string $f): bool => str_starts_with($f, 'src/')
            || \in_array($f, ['LICENSE', 'README.md', 'composer.json'], true)));
        $this->assertGreaterThan(20, \count($shipped));
        foreach ($shipped as $f) {
            $this->assertDoesNotMatchRegularExpression(self::NOT_PUBLISHED, (string) file_get_contents("$root/$f"), $f);
        }
    }

    public function testTheArchivesCarryTheLibraryItsLicenseAndNoTest(): void
    {
        // .gitattributes export-ignore: what git archive, composer archive and the zip of a tag leave out
        $ignored = [];
        foreach (file(\dirname(__DIR__) . '/.gitattributes', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^(\S+)\s+export-ignore$/', trim($line), $m) === 1) {
                $ignored[] = $m[1];
            }
        }
        foreach (['/tests', '/.github', '/phpunit.xml.dist'] as $out) {
            $this->assertContains($out, $ignored);
        }
        foreach (['/src', '/LICENSE', '/README.md', '/composer.json'] as $in) {
            $this->assertNotContains($in, $ignored);
        }
    }

    public function testEveryClassLoadsFromItsPsr4Path(): void
    {
        $root = \dirname(__DIR__) . '/src';
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $n = 0;
        foreach ($it as $f) {
            if ($f->getExtension() !== 'php') {
                continue;
            }
            $rel = substr($f->getPathname(), \strlen($root) + 1, -4);
            $class = 'Redu\\Sandbox\\' . str_replace('/', '\\', $rel);
            $this->assertTrue(class_exists($class) || interface_exists($class) || enum_exists($class), "$class does not load");
            $n++;
        }
        $this->assertGreaterThan(20, $n);
    }

    public function testNoSourceFileNeedsMoreThanPhp82(): void
    {
        // PHP 8.3 and later syntax this package must not use: typed class constants, json_validate,
        // #[\Override], property hooks, asymmetric visibility
        $root = \dirname(__DIR__) . '/src';
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $code = (string) file_get_contents($f->getPathname());
            $this->assertDoesNotMatchRegularExpression('/\bconst\s+(int|string|float|bool|array)\s+[A-Z_]+\s*=/', $code, $f->getPathname());
            $this->assertStringNotContainsString('json_validate(', $code, $f->getPathname());
            $this->assertStringNotContainsString('#[\Override]', $code, $f->getPathname());
            $this->assertDoesNotMatchRegularExpression('/\b(public|protected|private)\((set)\)/', $code, $f->getPathname());
            $this->assertDoesNotMatchRegularExpression('/\bnew\s+[A-Za-z\\\\]+\([^)]*\)->/', $code, $f->getPathname() . ': new X()->y() needs PHP 8.4');
        }
    }
}
