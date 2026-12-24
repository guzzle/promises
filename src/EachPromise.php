<?php

declare(strict_types=1);

namespace GuzzleHttp\Promise;

/**
 * Represents a promise that iterates over many promises and invokes
 * side-effect functions in the process.
 *
 * @template TKey of array-key
 * @template TValue
 * @template TReason
 *
 * @implements PromisorInterface<mixed, mixed>
 *
 * @final
 */
class EachPromise implements PromisorInterface
{
    use NonSerializableTrait;

    /** @var array<int, PromiseInterface<mixed, mixed>>|null */
    private ?array $pending = [];

    private int $nextPendingIndex = 0;

    /** @var \Iterator<TKey, TValue|PromiseInterface<TValue, TReason>>|null */
    private ?\Iterator $iterable;

    /** @var (callable(int): int)|int|null */
    private $concurrency;

    /** @var (callable(TValue, TKey, PromiseInterface<mixed, mixed>): mixed)|null */
    private $onFulfilled;

    /** @var (callable(TReason, TKey, PromiseInterface<mixed, mixed>): mixed)|null */
    private $onRejected;

    /** @var Promise<mixed, mixed>|null */
    private ?Promise $aggregate = null;

    private bool $refilling = false;

    private bool $cursorConsumed = false;

    /**
     * Configuration hash can include the following key value pairs:
     *
     * - fulfilled: (callable) Invoked when a promise fulfills. The function
     *   is invoked with three arguments: the fulfillment value, the index
     *   position from the iterable list of the promise, and the aggregate
     *   promise that manages all of the promises. The aggregate promise may
     *   be resolved from within the callback to short-circuit the promise.
     * - rejected: (callable) Invoked when a promise is rejected. The
     *   function is invoked with three arguments: the rejection reason, the
     *   index position from the iterable list of the promise, and the
     *   aggregate promise that manages all of the promises. The aggregate
     *   promise may be resolved from within the callback to short-circuit
     *   the promise.
     * - concurrency: (integer) Pass this configuration option to limit the
     *   allowed number of outstanding concurrently executing promises,
     *   creating a capped pool of promises. There is no limit by default.
     *
     * @param iterable<TKey, TValue|PromiseInterface<TValue, TReason>> $iterable Promises or values to iterate.
     * @param array{
     *     fulfilled?: callable(TValue, TKey, PromiseInterface<mixed, mixed>): mixed,
     *     rejected?: callable(TReason, TKey, PromiseInterface<mixed, mixed>): mixed,
     *     concurrency?: int|(callable(int): int)
     * } $config Configuration options
     */
    public function __construct(iterable $iterable, array $config = [])
    {
        $this->iterable = Create::iterFor($iterable);

        if (isset($config['concurrency'])) {
            $this->concurrency = $config['concurrency'];
        }

        if (isset($config['fulfilled'])) {
            $this->onFulfilled = $config['fulfilled'];
        }

        if (isset($config['rejected'])) {
            $this->onRejected = $config['rejected'];
        }
    }

    /**
     * @return PromiseInterface<mixed, mixed>
     */
    public function promise(): PromiseInterface
    {
        if ($this->aggregate) {
            return $this->aggregate;
        }

        try {
            $this->createPromise();
            $this->iterable->rewind();
            $this->refillPending();
            if (!$this->pending) {
                Utils::queue()->add(function (): void {
                    if (!$this->aggregate || $this->aggregate->isResolved()) {
                        return;
                    }

                    try {
                        $this->checkIfFinished();
                    } catch (\Throwable $e) {
                        $this->rejectIfPending($e);
                    }
                });
            }
        } catch (\Throwable $e) {
            $this->rejectIfPending($e);
        }

        return $this->aggregate;
    }

    private function createPromise(): void
    {
        $this->aggregate = new Promise(function (): void {
            while (true) {
                if ($this->checkIfFinished()) {
                    return;
                }
                reset($this->pending);
                // Consume a potentially fluctuating list of promises while
                // ensuring that indexes are maintained (precluding array_shift).
                while ($promise = current($this->pending)) {
                    next($this->pending);
                    $promise->wait();
                    if ($this->aggregate->isResolved()) {
                        return;
                    }
                }
                // Refill and re-sweep; give up only when nothing remains.
                $this->refillPending();
                if ($this->aggregate->isResolved() || !$this->pending) {
                    return;
                }
            }
        });

        // Clear the references when the promise is resolved.
        $clearFn = function (): void {
            $this->iterable = $this->concurrency = $this->pending = null;
            $this->onFulfilled = $this->onRejected = null;
            $this->nextPendingIndex = 0;
        };

        $this->aggregate->then($clearFn, $clearFn);
    }

    private function refillPending(): void
    {
        // Using the iterator can run the task queue, and with it further steps.
        // They must not touch it again: a running generator cannot be resumed.
        if ($this->refilling) {
            return;
        }

        $this->refilling = true;

        try {
            // Finish without asking for more slots when nothing is left.
            if (!$this->pending && $this->cursorConsumed) {
                $this->iterable->next();
                $this->cursorConsumed = false;
                if ($this->aggregate->isResolved() || $this->checkIfFinished()) {
                    return;
                }
            }

            $limit = $this->concurrency ?: \PHP_INT_MAX;
            if (is_callable($limit)) {
                $limit = $limit(count($this->pending));
            }

            // Only advance once there is room, so that no item is skipped and
            // generators are not resumed before their next value is needed.
            while (!$this->aggregate->isResolved() && count($this->pending) < $limit) {
                if ($this->cursorConsumed) {
                    $this->iterable->next();
                    $this->cursorConsumed = false;
                } elseif ($this->iterable->valid()) {
                    $this->addPending();
                } else {
                    if ($this->pending) {
                        // Callbacks may still append items; look again later.
                        $this->cursorConsumed = true;
                    } elseif ($this->nextPendingIndex > 0) {
                        $this->aggregate->resolve(null);
                    }

                    return;
                }
            }
        } catch (\Throwable $e) {
            $this->rejectIfPending($e);
        } finally {
            $this->refilling = false;
        }
    }

    private function addPending(): void
    {
        $promise = Create::promiseFor($this->iterable->current());
        if ($this->aggregate->isResolved()) {
            return;
        }
        $key = $this->iterable->key();
        $this->cursorConsumed = true;

        // Iterable keys may not be unique, so we use a counter to
        // guarantee uniqueness
        $idx = $this->nextPendingIndex++;

        // Reserve the slot first, as then() can settle the item and free it.
        $this->pending[$idx] = $promise;
        $promise = $promise->then(
            function (mixed $value) use ($idx, $key): void {
                $this->step($idx, $key, $value, $this->onFulfilled);
            },
            function (mixed $reason) use ($idx, $key): void {
                $this->step($idx, $key, $reason, $this->onRejected);
            }
        );
        if (isset($this->pending[$idx])) {
            $this->pending[$idx] = $promise;
        }
    }

    /**
     * @param TKey           $key
     * @param TValue|TReason $value
     */
    private function step(int $idx, mixed $key, mixed $value, ?callable $callback): void
    {
        try {
            if ($callback) {
                $callback($value, $key, $this->aggregate);
            }

            // If the promise was already resolved, then ignore this step.
            if ($this->aggregate->isResolved()) {
                return;
            }

            unset($this->pending[$idx]);
            $this->refillPending();
        } catch (\Throwable $e) {
            $this->rejectIfPending($e);
        }
    }

    private function rejectIfPending(\Throwable $e): void
    {
        if (!$this->aggregate->isResolved()) {
            $this->aggregate->reject($e);
        }
    }

    /** @phpstan-impure */
    private function checkIfFinished(): bool
    {
        if (!$this->pending && !$this->iterable->valid()) {
            // Resolve the promise if there's nothing left to do.
            $this->aggregate->resolve(null);

            return true;
        }

        return false;
    }
}
