<?php

namespace App\Data\Image\Registry;

use App\Data\Image\ImageDiskData;
use App\Data\Transformers\JsonObjectTransformer;
use App\Enums\Image\ImageDiskRole;
use App\Enums\Image\RegistryImportStatus;
use App\Rules\ValidHardwareProfile;
use App\Services\Images\OsProfiles;
use Illuminate\Support\Arr;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/**
 * One entry in a published catalog, in the panel's own terms.
 *
 * The catalog's wire format is not this model's problem past this class: a
 * template arrives as a group of disks, a captured `qm config` and a floor, and
 * leaves as the three things an import needs -- disks the panel can already
 * store, an `ostype`, and a hardware overlay. Everything the panel cannot use
 * is dropped here rather than carried around and stripped later.
 */
class RegistryTemplateData extends Data
{
    /**
     * Catalog keys that are not `qm create` parameters.
     *
     * The catalog documents its hardware block as mapping 1:1 onto `qm
     * create` with one exception, `net_model`, which names only the NIC model
     * because the bridge and MAC belong to whoever builds the guest.
     *
     * `tpm` is a second exception but is NOT dropped here. It names a volume to
     * allocate rather than a setting to pass, so it is carried into the overlay
     * and stripped later by {@see OsProfiles::proxmoxKeys()}, the same way the
     * catalog's own installers treat it. Dropping it at import instead cost
     * every Windows image its TPM, which Server 2025 requires to boot.
     */
    private const NOT_PROXMOX_KEYS = ['net_model'];

    public function __construct(
        /** The catalog's own name for this entry, e.g. `ubuntu-24.04-amd64`. */
        public string $slug,
        public string $groupSlug,
        public string $groupName,
        public string $display,
        public string $arch,
        public string $ostype,
        public ?string $description,
        /**
         * When the catalog says this build was made.
         *
         * Second-resolution and unique per build, which is why the panel no
         * longer derives a version number from it: truncating it to a date was
         * what made two builds of one recipe on one day collide.
         */
        public string $builtAt,
        /** @var DataCollection<int, ImageDiskData> */
        public DataCollection $disks,
        /** @var array<string, mixed> The overlay an imported definition gets, already stripped. */
        #[WithTransformer(JsonObjectTransformer::class)]
        public array $hardware,
        /** Total bytes a node transfers for this entry. */
        public int $size,
        /** The provisioned size of the system disk: the smallest plan that fits. */
        public int $minimumDisk,
        public RegistryImportStatus $status = RegistryImportStatus::NEW,
        /** The build number the panel imported this entry as, if it did. */
        public ?string $importedVersion = null,
    ) {}

    /**
     * @param  array<string, mixed>  $group
     * @param  array<string, mixed>  $template
     */
    public static function fromRegistry(array $group, array $template): self
    {
        $disks = collect(Arr::get($template, 'disks', []))
            ->map(fn (array $disk): ImageDiskData => self::diskFrom($disk))
            ->values();

        $system = $disks->first(fn (ImageDiskData $disk): bool => $disk->isSystem());
        $ostype = (string) Arr::get($template, 'hardware.ostype', 'l26');

        return new self(
            slug: (string) $template['name'],
            groupSlug: (string) $group['id'],
            groupName: (string) ($group['display_name'] ?? $group['id']),
            display: (string) ($template['display'] ?? $template['name']),
            arch: (string) ($template['arch'] ?? 'amd64'),
            ostype: $ostype,
            description: Arr::get($template, 'description'),
            builtAt: (string) ($template['built_at'] ?? ''),
            disks: ImageDiskData::collect($disks->all(), DataCollection::class),
            hardware: self::hardwareFrom(Arr::get($template, 'hardware', []), $system),
            size: (int) $disks->sum(fn (ImageDiskData $disk): int => $disk->size),
            minimumDisk: $system->virtualSize ?? 0,
        );
    }

    /**
     * The disks, hashes and sizes this entry is identified by.
     *
     * Content rather than a version number, because the catalog publishes no
     * version number: two fetches describing the same bytes are the same build,
     * and a rebuild is a different one.
     *
     * @return array<int, string>
     */
    public function diskHashes(): array
    {
        $hashes = $this->disks->toCollection()
            ->map(fn (ImageDiskData $disk): string => $disk->sha256)
            ->all();

        sort($hashes);

        return $hashes;
    }

    /**
     * @param  array<string, mixed>  $disk
     */
    private static function diskFrom(array $disk): ImageDiskData
    {
        $size = (int) ($disk['size'] ?? 0);

        return new ImageDiskData(
            slot: (string) ($disk['slot'] ?? 'scsi0'),
            role: ImageDiskRole::from((string) ($disk['role'] ?? 'system')),
            // A catalog hosts its own files, so an import is a link and never
            // an upload: the hash is already published and the bytes never
            // pass through the panel.
            url: (string) ($disk['url'] ?? ''),
            path: null,
            sha256: (string) ($disk['sha256'] ?? ''),
            size: $size,
            // Only the system disk declares one. A varstore is a raw file that
            // is its own provisioned size.
            virtualSize: self::bytesFrom(Arr::get($disk, 'virtual_size')) ?? $size,
            format: (string) ($disk['format'] ?? 'qcow2'),
            options: collect(Arr::get($disk, 'options', []))
                ->filter(fn ($value): bool => is_string($value) || is_int($value))
                ->all(),
        );
    }

    /**
     * The hardware overlay an imported definition gets.
     *
     * Kept verbatim apart from three removals, because the catalog captures
     * it from the machine it actually built and booted rather than writing it
     * by hand: `ostype` has its own column, the keys the panel composes at
     * build time would silently overwrite the disk being imported into, and the
     * catalog's own non-Proxmox keys would fail the create call. `ciuser`
     * stays: it names the account the server's password and SSH keys go to.
     *
     * @param  array<string, mixed>  $hardware
     * @return array<string, mixed>
     */
    private static function hardwareFrom(array $hardware, ?ImageDiskData $system): array
    {
        $overlay = collect($hardware)
            ->reject(fn ($value, string $key): bool => $key === 'ostype'
                || in_array($key, self::NOT_PROXMOX_KEYS, true)
                || in_array($key, ValidHardwareProfile::COMPUTED_KEYS, true)
                || preg_match(ValidHardwareProfile::COMPUTED_PATTERN, $key))
            ->all();

        // Only when it differs from what the OS profile already says, so the
        // admin form shows an inherited value as inherited rather than as
        // something the import decided.
        $ostype = (string) ($hardware['ostype'] ?? 'l26');
        $slot = $system?->slot;

        if (filled($slot) && $slot !== (OsProfiles::defaults($ostype)['boot_disk_slot'] ?? null)) {
            $overlay['boot_disk_slot'] = $slot;
        }

        return $overlay;
    }

    /**
     * `32G` as the catalog writes it, in bytes.
     *
     * Binary units, matching `qemu-img`: a `32G` image is 32 GiB of provisioned
     * space, and reading it as 32 * 10^9 would put the plan floor below the
     * disk that actually arrives.
     */
    private static function bytesFrom(mixed $value): ?int
    {
        if (is_numeric($value)) {
            return (int) $value > 0 ? (int) $value : null;
        }

        if (! is_string($value) || ! preg_match('/^\s*([\d.]+)\s*([KMGTP])?i?B?\s*$/i', $value, $matches)) {
            return null;
        }

        $multiplier = match (strtoupper($matches[2] ?? '')) {
            'K' => 1024 ** 1,
            'M' => 1024 ** 2,
            'G' => 1024 ** 3,
            'T' => 1024 ** 4,
            'P' => 1024 ** 5,
            default => 1,
        };

        $bytes = (int) round(((float) $matches[1]) * $multiplier);

        return $bytes > 0 ? $bytes : null;
    }
}
