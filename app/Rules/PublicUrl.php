<?php

namespace App\Rules;

use App\Exceptions\Outbound\BlockedDestinationException;
use App\Exceptions\Outbound\UnresolvedHostException;
use App\Support\Outbound\DestinationGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A URL the {@see DestinationGuard} lets the panel, or a node on its behalf, fetch. */
class PublicUrl implements ValidationRule
{
    /**
     * @param  bool  $mustResolve  Whether a host with no address is refused too. For a URL that is
     *                             checked again when it's used, it can wait until then.
     */
    public function __construct(private bool $mustResolve = true) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Anything else is the `url` rule's to refuse.
        if (! is_string($value) || parse_url($value, PHP_URL_HOST) === null) {
            return;
        }

        try {
            app(DestinationGuard::class)->addressFor($value);
        } catch (BlockedDestinationException $e) {
            $fail($e->getMessage());
        } catch (UnresolvedHostException $e) {
            if ($this->mustResolve) {
                $fail($e->getMessage());
            }
        }
    }
}
