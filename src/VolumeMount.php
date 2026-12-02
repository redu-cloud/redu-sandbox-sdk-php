<?php

declare(strict_types=1);

namespace Redu\Sandbox;

/**
 * A volume of yours to attach and mount at a create (Sandboxes::create(volumes: ...)):
 *
 *     new Redu\Sandbox\VolumeMount($volumeId, mountPath: '/work')
 *
 * The client checks only that the id is given. What a mount path may be (absolute; not in /proc, /sys, /dev, /run,
 * /etc, /usr, /bin, /sbin, /lib, /lib64, /boot, /var, /tmp or /; no two at the same place or one inside the other) is
 * redu's to check: 400 validation_error, with the field's path in $details.
 */
final readonly class VolumeMount
{
    /**
     * @param string $id a volume's id (GET /v1/volumes/list)
     * @param string|null $mountPath where it is mounted in the sandbox; null: redu's default, /mnt/volumes/<id>
     * @param bool|null $format null or true: a volume on which no filesystem, partition table or other signature is
     *                          found is formatted (so a blank one, and one written raw, loses its data); false: such
     *                          a volume fails the create instead. A volume with a signature is mounted as it is.
     */
    public function __construct(
        public string $id,
        public ?string $mountPath = null,
        public ?bool $format = null,
    ) {
        if ($id === '') {
            throw new \InvalidArgumentException('redu: a volume to attach needs its id (GET /v1/volumes/list)');
        }
    }

    /**
     * The volume as POST /v1/sandboxes takes it (one of "volumes"): only the fields given.
     *
     * @return array<string, string|bool>
     */
    public function toArray(): array
    {
        $out = ['id' => $this->id];
        if ($this->mountPath !== null) {
            $out['mount_path'] = $this->mountPath;
        }
        if ($this->format !== null) {
            $out['format'] = $this->format;
        }
        return $out;
    }
}
