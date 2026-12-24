<?php

namespace App\Support\OpenApi;

use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\RouteInfo;

/** laravel-data answers every POST with 201, whatever the endpoint does. */
class CreatedStatus extends OperationExtension
{
    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        if ($routeInfo->method !== 'post') {
            return;
        }

        foreach ($operation->responses ?? [] as $response) {
            if (! $response instanceof Response || $response->code !== 200 || ! $response->getAttribute(LaravelDataToSchema::FROM_DATA)) {
                continue;
            }

            $response->setCode(201);

            // An endpoint that sometimes answers with more, such as an invite, has that as its own.
            foreach ($operation->responses as $otherIndex => $other) {
                if ($other instanceof Response && $other !== $response && $other->code === 201) {
                    $response->setContent('application/json', Schema::fromType((new AnyOf)->setItems([
                        $response->getContent('application/json')->type,
                        $other->getContent('application/json')->type,
                    ])));
                    unset($operation->responses[$otherIndex]);
                }
            }
        }

        $operation->responses = array_values($operation->responses ?? []);
    }
}
