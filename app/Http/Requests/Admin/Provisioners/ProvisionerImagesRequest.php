<?php

namespace App\Http\Requests\Admin\Provisioners;

use App\Http\Requests\BaseApiRequest;
use App\Models\ImageDefinition;
use App\Models\Provisioner;
use App\Services\Images\OsProfiles;
use Illuminate\Validation\Validator;

class ProvisionerImagesRequest extends BaseApiRequest
{
    /** The same cap the image form has. */
    public const MAX_PER_IMAGE = 10;

    public function rules(): array
    {
        return [
            'image_uuids' => 'present|array',
            'image_uuids.*' => 'uuid|distinct|exists:image_definitions,uuid',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $provisioner = $this->parameter('provisioner', Provisioner::class);

                // Only the images it would be added to. One it already runs on
                // stays, even if it would not be allowed on today.
                $added = ImageDefinition::query()
                    ->whereIn('uuid', $this->imageUuids())
                    ->whereDoesntHave('provisioners', fn ($query) => $query->whereKey($provisioner->id))
                    ->withCount('provisioners')
                    ->get();

                foreach ($added as $image) {
                    $key = 'image_uuids.'.array_search($image->uuid, $this->imageUuids(), true);

                    if (OsProfiles::isWindows($image->ostype)) {
                        $validator->errors()->add($key, __(':image is a Windows image. Provisioners run on Linux images only.', ['image' => $image->name]));
                    } elseif ($image->provisioners_count >= self::MAX_PER_IMAGE) {
                        $validator->errors()->add($key, __(':image already runs :max_per_image provisioners.', ['image' => $image->name, 'max_per_image' => self::MAX_PER_IMAGE]));
                    }
                }
            },
        ];
    }

    /**
     * @return list<string>
     */
    public function imageUuids(): array
    {
        return array_values($this->input('image_uuids') ?? []);
    }
}
