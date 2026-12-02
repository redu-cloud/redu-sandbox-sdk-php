<?php

declare(strict_types=1);

namespace Redu\Sandbox\Tests;

use Redu\Sandbox\FileRange;
use Redu\Sandbox\ReduException;
use Redu\Sandbox\Sandboxes;
use Redu\Sandbox\Tests\Support\ReduTestCase;

/** Files in a sandbox: whole reads, ranges, large files in parts, and writes. */
final class FilesTest extends ReduTestCase
{
    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->id = $this->fake->addSandbox();
    }

    private const FILES = '/\/files$/';

    public function testWriteThenReadTheSameBytes(): void
    {
        $s = $this->client()->sandboxes;
        $bytes = "print('hi')\n\x00\xff binary";
        $w = $s->writeFile($this->id, '/root/app/main file.py', $bytes, '0644');
        $this->assertSame('/root/app/main file.py', $w->path);
        $this->assertSame(\strlen($bytes), $w->bytes);
        $put = $this->requestsTo('PUT', self::FILES)[0];
        $this->assertSame('application/octet-stream', $put['headers']['content-type']);
        $this->assertSame('path=%2Froot%2Fapp%2Fmain%20file.py&mode=0644', $put['query']);
        $this->assertSame($bytes, $s->readFile($this->id, '/root/app/main file.py'));
        $get = $this->requestsTo('GET', self::FILES)[0];
        $this->assertSame('application/octet-stream, application/json', $get['headers']['accept']);
        $this->assertArrayNotHasKey('range', $get['headers']);
    }

    public function testAnEmptyFileIsWrittenAndRead(): void
    {
        $s = $this->client()->sandboxes;
        $this->assertSame(0, $s->writeFile($this->id, '/tmp/empty', '')->bytes);
        $this->assertSame('', $s->readFile($this->id, '/tmp/empty'));
        $this->assertSame([], iterator_to_array($s->readFileRanges($this->id, '/tmp/empty')));
    }

    public function testRefusalsBeforeAnythingIsSent(): void
    {
        $s = $this->client()->sandboxes;
        foreach ([
            fn () => $s->readFile($this->id, 'relative/path'),
            fn () => $s->readFile($this->id, '/' . str_repeat('a', 4096)),
            fn () => $s->readFile($this->id, "/a\0b"),
            fn () => $s->writeFile($this->id, '/x', 'data', '999'),
            fn () => $s->writeFile($this->id, '/x', str_repeat('a', Sandboxes::FILE_WRITE_MAX_BYTES + 1)),
            fn () => $s->readFileRange($this->id, '/x', -1),
            fn () => $s->readFileRanges($this->id, '/x', chunkBytes: -5),
        ] as $i => $call) {
            try {
                $call();
                $this->fail("call $i was not refused");
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertSame([], $this->requestsTo('GET', self::FILES));
        $this->assertSame([], $this->requestsTo('PUT', self::FILES));
        $this->assertSame(12517376, Sandboxes::FILE_WRITE_MAX_BYTES);
    }

    public function testTheLargestFileIsSent(): void
    {
        $w = $this->client()->sandboxes->writeFile($this->id, '/tmp/big', str_repeat('z', Sandboxes::FILE_WRITE_MAX_BYTES));
        $this->assertSame(Sandboxes::FILE_WRITE_MAX_BYTES, $w->bytes);
        $this->assertSame(Sandboxes::FILE_WRITE_MAX_BYTES, $this->requestsTo('PUT', self::FILES)[0]['length']);
    }

    public function testMissingFileAndTooLarge(): void
    {
        $s = $this->client()->sandboxes;
        $e = $this->refusal(fn () => $s->readFile($this->id, '/nope'));
        $this->assertSame('file_not_found', $e->errorCode);
        $this->assertSame(404, $e->status);
        $this->fake->set(['fileReadMax' => 4]);
        $s->writeFile($this->id, '/f', '0123456789');
        $e = $this->refusal(fn () => $s->readFile($this->id, '/f'));
        $this->assertSame('file_too_large', $e->errorCode);
        $this->assertSame(413, $e->status);
        $this->assertStringContainsString('10 bytes', $e->getMessage());
    }

    public function testReadFileRangeFollowsContentRange(): void
    {
        $s = $this->client()->sandboxes;
        $s->writeFile($this->id, '/f', '0123456789');
        $r = $s->readFileRange($this->id, '/f', 2, 3);
        $this->assertEquals(new FileRange('234', 2, 5, 10), $r);
        $this->assertSame('bytes=2-4', $this->requestsTo('GET', self::FILES)[0]['headers']['range']);
        $r = $s->readFileRange($this->id, '/f', 7);
        $this->assertEquals(new FileRange('789', 7, 10, 10), $r);
        $this->assertSame('bytes=7-', $this->requestsTo('GET', self::FILES)[1]['headers']['range']);
        $e = $this->refusal(fn () => $s->readFileRange($this->id, '/f', 10));
        $this->assertSame('range_not_satisfiable', $e->errorCode);
        $this->assertSame(416, $e->status);
    }

    public function testReadLargeFileInParts(): void
    {
        $s = $this->client()->sandboxes;
        $this->fake->set(['fileReadMax' => 4]);
        $s->writeFile($this->id, '/f', '0123456789');
        $sink = fopen('php://memory', 'w+');
        $this->assertSame(10, $s->readLargeFile($this->id, '/f', $sink));
        rewind($sink);
        $this->assertSame('0123456789', stream_get_contents($sink));
        $this->assertCount(3, $this->requestsTo('GET', self::FILES));

        $got = '';
        $this->assertSame(7, $s->readLargeFile($this->id, '/f', static function (string $b) use (&$got): void {
            $got .= $b;
        }, offset: 3, chunkBytes: 2));
        $this->assertSame('3456789', $got);
    }

    public function testReadFileRangesWithAnUnknownSizeEndsAtThePastTheEndRefusal(): void
    {
        $s = $this->client()->sandboxes;
        $this->fake->set(['fileReadMax' => 4, 'unknownSize' => true]);
        $s->writeFile($this->id, '/proc-like', 'abcdefghij');
        $parts = iterator_to_array($s->readFileRanges($this->id, '/proc-like'), false);
        $this->assertSame(['abcd', 'efgh', 'ij'], array_map(static fn (FileRange $p) => $p->data, $parts));
        $this->assertSame(-1, $parts[0]->size);
        $this->assertCount(4, $this->requestsTo('GET', self::FILES), 'the fourth read is past the end: 416');
    }

    public function testAFileReadIsNotSentAgainAfterALostAnswer(): void
    {
        $s = $this->client()->sandboxes;
        $s->writeFile($this->id, '/f', 'x');
        $this->fake->inject(['method' => 'GET', 'path' => self::FILES, 'respond' => self::proxyPage(502)]);
        $e = $this->refusal(fn () => $s->readFile($this->id, '/f'));
        $this->assertSame('bad_gateway', $e->errorCode);
        $this->assertCount(1, $this->requestsTo('GET', self::FILES));
        $this->assertSame(ReduException::codeForStatus(502), $e->errorCode);
    }
}
