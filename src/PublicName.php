<?php

declare(strict_types=1);

namespace Redu\Sandbox;

use Redu\Sandbox\Internal\Fields;

/**
 * A public https name of a sandbox: its id (for Sandboxes::removePublicName()), the name, and the port in the
 * sandbox it reaches.
 */
final readonly class PublicName
{
    public string $id;
    public string $domain;
    public int $port;
    public string $url;

    /** @param array<string, mixed> $data the JSON object redu answered */
    public function __construct(array $data)
    {
        $f = new Fields($data);
        $id = $data['id'] ?? '';
        $this->id = \is_int($id) ? (string) $id : $f->str('id');
        $this->domain = $f->str('domain');
        $this->port = $f->int('port');
        $this->url = $f->str('url');
    }
}
