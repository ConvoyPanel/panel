<?php

namespace App\Support\Api;

use App\Exceptions\Http\Api\UnknownParameterException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;

/**
 * Finds what a request sent that its form request has no rule for.
 *
 * Laravel leaves such fields out of the validated data and says nothing, so an integration that
 * misspells one gets a 200 for a change that wasn't made.
 */
class UnknownFields
{
    /** Fields that were taken once, and are still sent and ignored. */
    private const RETIRED = ['should_create_vm', 'settings.should_create_vm'];

    public function __construct(private Container $container) {}

    public function refuse(FormRequest $request): void
    {
        // A request that takes no fields has no rules, as Laravel allows.
        $rules = method_exists($request, 'rules') ? $this->container->call([$request, 'rules']) : [];
        $unknown = $this->in($this->sent($request), $rules);

        if ($unknown !== []) {
            throw UnknownParameterException::named($unknown);
        }
    }

    /** For an endpoint that takes no fields at all. */
    public function refuseAll(Request $request): void
    {
        $sent = array_map(strval(...), array_keys($this->sent($request)));

        if ($sent !== []) {
            throw UnknownParameterException::named($sent);
        }
    }

    /**
     * @param  array<mixed>  $input
     * @param  array<string, mixed>  $rules
     * @return list<string>
     */
    public function in(array $input, array $rules): array
    {
        $known = array_map(fn (string $rule): array => explode('.', $rule), array_keys($rules));

        return array_values(array_diff($this->walk($input, $known, ''), self::RETIRED));
    }

    /**
     * The body as it was sent, since a form request adds to its own copy, and the query string.
     *
     * @return array<mixed>
     */
    private function sent(Request $request): array
    {
        $body = $request->isJson()
            ? json_decode($request->getContent(), true)
            : $request->request->all();

        $sent = array_replace($request->query->all(), is_array($body) ? $body : []);

        unset($sent['_method'], $sent['_token']);

        return $sent;
    }

    /**
     * @param  array<mixed>  $input
     * @param  list<list<string>>  $known  what may follow at this depth
     * @return list<string>
     */
    private function walk(array $input, array $known, string $prefix): array
    {
        $unknown = [];

        foreach ($input as $key => $value) {
            $key = (string) $key;
            $matching = array_filter($known, fn (array $path): bool => $path[0] === $key || $path[0] === '*');

            // Laravel's `confirmed` rule reads a field of its own.
            if ($matching === [] && ! (str_ends_with($key, '_confirmation') && in_array([substr($key, 0, -13)], $known, true))) {
                $unknown[] = $prefix.$key;

                continue;
            }

            $below = array_values(array_filter(array_map(fn (array $path): array => array_slice($path, 1), $matching)));

            // No rule goes deeper, so the field's own rule judges what is in it.
            if (is_array($value) && $below !== []) {
                array_push($unknown, ...$this->walk($value, $below, $prefix.$key.'.'));
            }
        }

        return $unknown;
    }
}
