<?php

namespace App\Models;

use App\Data\Provisioner\ProvisionerFieldData;
use App\Rules\WindowsPassword;
use App\Services\Images\OsProfiles;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Ramsey\Uuid\Uuid;

/**
 * A type of image -- "Ubuntu 24.04" -- and everything needed to boot one.
 *
 * It holds no bytes. What it holds is the half of a Proxmox template that a
 * clone used to supply for free: the `ostype` every cloud-init decision branches
 * on, and the hardware keys that decide whether the guest finds its root disk at
 * all. Getting `scsihw` wrong here is `0x7B INACCESSIBLE_BOOT_DEVICE` on Windows,
 * which is why `hardware` is a merge over a per-OS default rather than a form an
 * admin has to complete: an unset key inherits, it does not clear.
 *
 * @property int $id
 * @property string $uuid
 * @property int $image_group_id
 * @property string $name
 * @property ?string $registry_slug
 * @property ?string $description
 * @property bool $is_admin_only
 * @property string $ostype
 * @property array $hardware
 * @property int $sort_order Lower first within its group; ties sort by name.
 * @property ImageGroup $group
 * @property EloquentCollection<int, Provisioner> $provisioners
 */
class ImageDefinition extends Model
{
    public static array $validationRules = [
        'image_group_id' => 'required|integer|exists:image_groups,id',
        'name' => 'required|string|max:40',
        'description' => 'nullable|string|max:1000',
        'is_admin_only' => 'sometimes|boolean',
        'ostype' => 'required|string|max:20',
        'hardware' => 'sometimes|array',
        // Lower first within its group; ties sort by name.
        'sort_order' => 'sometimes|integer|min:0|max:65535',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_admin_only' => 'boolean',
            'hardware' => 'array',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * Names the relation Laravel uses to look up a version from the URL, as in
     * `/image-groups/{image_group}/images/{image_definition}/versions/{image_version}`.
     *
     * The lookup goes through the definition, so a version that belongs to another
     * definition is a 404. Laravel would look for `imageVersions()`, from the
     * parameter name. Ours is `versions()`, so without this the route fails with
     * a 500.
     */
    protected function childRouteBindingRelationshipName($childType): string
    {
        return $childType === 'image_version'
            ? 'versions'
            : parent::childRouteBindingRelationshipName($childType);
    }

    /**
     * @return BelongsTo<ImageGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(ImageGroup::class, 'image_group_id');
    }

    /**
     * @return HasMany<ImageVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(ImageVersion::class);
    }

    /**
     * The scripts a server built from this image runs on first boot, in the
     * order they run.
     *
     * @return BelongsToMany<Provisioner, $this>
     */
    public function provisioners(): BelongsToMany
    {
        return $this->belongsToMany(Provisioner::class, 'image_definition_provisioner')
            ->withPivot('position')
            ->orderByPivot('position');
    }

    /**
     * What whoever deploys this image is asked for, one entry per key.
     *
     * Two provisioners may ask for the same key -- a web server and a mail
     * server both wanting `domain` -- and that is one question, not two. The
     * first provisioner to declare a key names it, and the key is required if
     * any of them requires it.
     *
     * @return Collection<int, ProvisionerFieldData>
     */
    public function provisionerFields(): Collection
    {
        $fields = [];

        foreach ($this->provisioners as $provisioner) {
            foreach ($provisioner->fieldDefinitions() as $field) {
                if (isset($fields[$field->key])) {
                    $fields[$field->key]->required = $fields[$field->key]->required || $field->required;

                    continue;
                }

                $fields[$field->key] = clone $field;
            }
        }

        return collect(array_values($fields));
    }

    /**
     * The newest active version, which is what a new server gets.
     *
     * Ordered by the integer triple rather than the string so 1.10.0 beats
     * 1.9.0. Retired versions stay queryable because servers already built from
     * them still point at them; they are just never handed out again.
     */
    public function latestVersion(): ?ImageVersion
    {
        return $this->versions()
            ->where('is_active', true)
            ->orderByDesc('version_major')
            ->orderByDesc('version_minor')
            ->orderByDesc('version_patch')
            ->first();
    }

    /**
     * The version a server gets: the one a customer picked, or the newest when
     * they left it alone. A retired version can't be picked, and neither can a
     * version of another image, so both come back null.
     */
    public function offeredVersion(?string $uuid): ?ImageVersion
    {
        if (blank($uuid)) {
            return $this->latestVersion();
        }

        return $this->versions()
            ->where('uuid', $uuid)
            ->where('is_active', true)
            ->first();
    }

    /**
     * The hardware this definition actually provisions with.
     *
     * The stored `hardware` is an overlay, not a specification: whatever it does
     * not name comes from the `ostype`'s default. That is what lets the admin
     * form ask one question and still produce a complete `qm create` call.
     */
    public function effectiveHardware(): array
    {
        return OsProfiles::merge($this->ostype, $this->hardware ?? []);
    }

    /**
     * The account a server built from this image gives its password and SSH keys to. Null leaves it
     * to the default user of the image's distribution (`debian`, `ubuntu`), which only the guest knows.
     */
    public function loginAccount(): ?string
    {
        if (OsProfiles::isWindows($this->ostype)) {
            return WindowsPassword::ACCOUNT;
        }

        $user = $this->effectiveHardware()['ciuser'] ?? null;

        return is_string($user) && $user !== '' ? $user : null;
    }

    /** The slot a server built from this image boots from, and has its system disk in. */
    public function bootDiskSlot(): string
    {
        return $this->effectiveHardware()['boot_disk_slot'] ?? 'scsi0';
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (ImageDefinition $model): void {
            $model->uuid = Uuid::uuid4()->toString();
        });
    }
}
