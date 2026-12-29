<?php

namespace App\Http\Requests\Admin\Webhooks;

use App\Http\Requests\BaseApiRequest;
use App\Models\Webhook;
use App\Rules\NoBidiControls;
use App\Rules\PublicUrl;
use App\Support\Webhooks\WebhookEvents;
use Closure;

class WebhookRequest extends BaseApiRequest
{
    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $presence = $creating ? 'required' : 'sometimes';

        return [
            // Checked again on every delivery, so a host that doesn't resolve yet can be saved, and
            // so can the other fields of a webhook whose URL is refused by now.
            'url' => ['bail', $presence, 'string', 'max:2048', 'url:http,https', ...($this->changesUrl() ? [new PublicUrl(mustResolve: false)] : [])],
            // Shown as the webhook's name.
            'description' => ['sometimes', 'nullable', 'string', 'max:191', new NoBidiControls],
            'events' => [$presence, 'array', 'min:1', 'max:200'],
            'events.*' => [
                'bail',
                'required',
                'string',
                'distinct',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! WebhookEvents::isValidSubscription($value)) {
                        $fail(__(':value is not an event a webhook can subscribe to.', ['value' => $value]));
                    }
                },
            ],
            'is_enabled' => ['sometimes', 'boolean'],
            // Issues a new signing secret, returned once. Deliveries are also signed with the old one for 24 hours.
            'rotate_secret' => ['sometimes', 'boolean'],
        ];
    }

    /** The panel shows a URL without its password, so an edit sends it back that way. */
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $webhook = $this->route('webhook');

        if ($webhook instanceof Webhook && $this->input('url') === $webhook->displayUrl()) {
            $this->merge(['url' => $webhook->url]);
        }
    }

    private function changesUrl(): bool
    {
        $webhook = $this->route('webhook');

        return ! $webhook instanceof Webhook || $webhook->url !== $this->input('url');
    }
}
