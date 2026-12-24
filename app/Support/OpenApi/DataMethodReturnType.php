<?php

namespace App\Support\OpenApi;

use Dedoc\Scramble\Infer\Extensions\Event\MethodCallEvent;
use Dedoc\Scramble\Infer\Extensions\Event\StaticMethodCallEvent;
use Dedoc\Scramble\Infer\Extensions\MethodReturnTypeExtension;
use Dedoc\Scramble\Infer\Extensions\StaticMethodReturnTypeExtension;
use Dedoc\Scramble\Support\Type\ArrayType;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\GenericClassStringType;
use Dedoc\Scramble\Support\Type\IntegerType;
use Dedoc\Scramble\Support\Type\Literal\LiteralIntegerType;
use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/**
 * What laravel-data's own methods return, where their declared types say too little.
 *
 * `ServerDiskData::collect($disks)` is a list of ServerDiskData, though it is declared as a union
 * of everything it can be. `$data->toArray()` is that same object, without the `data` envelope.
 */
class DataMethodReturnType implements MethodReturnTypeExtension, StaticMethodReturnTypeExtension
{
    /** Marks an object that is sent without the `data` envelope. */
    public const BARE = 'bare';

    /** Marks an object whose response sets this status, in place of the one laravel-data picks. */
    public const STATUS = 'status';

    public function shouldHandle(ObjectType|string $type): bool
    {
        $class = is_string($type) ? $type : $type->name;

        return is_a($class, Data::class, true)
            || ($type instanceof Generic && $class === DataCollection::class);
    }

    public function getStaticMethodReturnType(StaticMethodCallEvent $event): ?Type
    {
        if ($event->getName() !== 'collect') {
            return null;
        }

        $into = $event->getArg('into', 1);
        $into = match (true) {
            $into instanceof LiteralStringType => $into->value,
            $into instanceof GenericClassStringType => $into->type->name ?? null,
            default => null,
        };
        $item = new ObjectType($event->getCallee());

        return $into === DataCollection::class
            ? new Generic(DataCollection::class, [new IntegerType, $item])
            : new ArrayType($item);
    }

    public function getMethodReturnType(MethodCallEvent $event): ?Type
    {
        $instance = $event->getInstance();

        if ($instance->name === DataCollection::class) {
            return match ($event->getName()) {
                'withoutWrapping' => new ArrayType($instance->templateTypes[1]),
                'include', 'exclude', 'only', 'except' => $instance,
                default => null,
            };
        }

        $status = $event->getArg('code', 0);

        // The object as a response is described like the object, with what differs marked on it.
        return match (true) {
            $event->getName() === 'toArray' => $this->marked($instance->name, self::BARE, true),
            $event->getName() === 'toResponse' => new ObjectType($instance->name),
            $event->getName() === 'withHeaders' => $instance,
            $event->getName() === 'setStatusCode' && $status instanceof LiteralIntegerType => $this->marked($instance->name, self::STATUS, $status->value),
            default => null,
        };
    }

    private function marked(string $class, string $mark, bool|int $value): ObjectType
    {
        $type = new ObjectType($class);
        $type->setAttribute($mark, $value);

        return $type;
    }
}
