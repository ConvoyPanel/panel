<?php

namespace App\Http\Controllers\Admin;

use App\Data\Provisioner\ProvisionerImageData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Admin\Provisioners\ProvisionerImagesRequest;
use App\Models\ImageDefinition;
use App\Models\Provisioner;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelData\DataCollection;

/**
 * Which images run a provisioner, seen from the provisioner.
 *
 * The image form sets the same thing from the other side, with the order.
 * Here an image only gains or loses this one script: one it gains runs it
 * after the others it already has.
 */
class ProvisionerImageController
{
    /** Every image, and whether it runs this provisioner. */
    public function index(Provisioner $provisioner)
    {
        return $this->images($provisioner);
    }

    /** Run it on exactly these images. */
    public function update(ProvisionerImagesRequest $request, Provisioner $provisioner)
    {
        $wanted = $request->imageUuids();

        DB::transaction(function () use ($provisioner, $wanted) {
            $current = $provisioner->images()->pluck('image_definitions.uuid')->all();

            $added = ImageDefinition::query()->whereIn('uuid', array_diff($wanted, $current))->get();
            $removed = ImageDefinition::query()->whereIn('uuid', array_diff($current, $wanted))->get();

            foreach ($added as $image) {
                $last = $image->provisioners()->max('image_definition_provisioner.position');

                $image->provisioners()->attach($provisioner, ['position' => $last === null ? 0 : $last + 1]);
            }

            $removed->each(fn (ImageDefinition $image) => $image->provisioners()->detach($provisioner));

            // The same entry an edit of the image's own list records.
            foreach ($added->concat($removed) as $image) {
                Audit::record(
                    AuditEvent::ADMIN_IMAGE_UPDATED,
                    subject: $image,
                    properties: ['name' => $image->name, 'changed' => ['provisioners']],
                );
            }
        });

        return $this->images($provisioner);
    }

    private function images(Provisioner $provisioner): DataCollection
    {
        $images = ImageDefinition::query()
            ->with(['group', 'provisioners:id'])
            ->join('image_groups', 'image_groups.id', '=', 'image_definitions.image_group_id')
            ->orderBy('image_groups.sort_order')
            ->orderBy('image_groups.name')
            ->orderBy('image_definitions.sort_order')
            ->orderBy('image_definitions.name')
            ->select('image_definitions.*')
            ->get();

        return ProvisionerImageData::collect(
            $images->map(fn (ImageDefinition $image): ProvisionerImageData => ProvisionerImageData::fromImage($image, $provisioner->id)),
            DataCollection::class,
        );
    }
}
