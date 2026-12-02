<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\AuditJson;

/** One read of a sandbox's audit log (Sandboxes::auditLog()). Read on from $nextSince while $more is true. */
final readonly class AuditLogPage
{
    /**
     * @param list<AuditEvent> $events oldest first
     * @param int $nextSince where the next read starts: give it as $since
     * @param bool $more true when more of the log may follow $nextSince
     */
    public function __construct(
        public array $events,
        public int $nextSince,
        public bool $more,
    ) {
    }

    /** A page from the text of redu's answer, or null when the text is not one. */
    public static function parse(#[\SensitiveParameter] string $text): ?self
    {
        try {
            $node = AuditJson::parse($text);
        } catch (\UnexpectedValueException) {
            return null;
        }
        if ($node['t'] !== 'object') {
            return null;
        }
        $f = [];
        foreach ($node['v'] as [$k, $v]) {
            $f['k' . $k] = $v;
        }
        $events = $f['kevents'] ?? null;
        $since = $f['knext_since'] ?? null;
        $more = $f['kmore'] ?? null;
        if ($events === null || $events['t'] !== 'array' || $since === null || $since['t'] !== 'number' || $more === null
            || !\in_array($more['t'], ['true', 'false'], true) || preg_match('/^\d{1,18}$/D', $since['v']) !== 1) {
            return null;
        }
        $out = [];
        foreach ($events['v'] as $e) {
            if ($e['t'] !== 'object') {
                return null;
            }
            $out[] = new AuditEvent(substr($text, $e['from'], $e['to'] - $e['from']), $e);
        }
        return new self($out, (int) $since['v'], $more['t'] === 'true');
    }
}
