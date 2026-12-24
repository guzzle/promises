<?php

declare(strict_types=1);

namespace GuzzleHttp\Promise;

/**
 * An immutable part of the wait list shared by descendant promises.
 *
 * @internal
 */
final class PromiseBatch
{
    use NonSerializableTrait;

    /**
     * @param non-empty-list<Promise<mixed, mixed>|self> $items
     */
    public function __construct(public int $level, public array $items)
    {
    }
}
