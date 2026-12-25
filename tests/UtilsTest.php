<?php

declare(strict_types=1);

namespace GuzzleHttp\Promise\Tests;

use GuzzleHttp\Promise\AggregateException;
use GuzzleHttp\Promise as P;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Promise\RejectionException;
use GuzzleHttp\Promise\TaskQueue;
use PHPUnit\Framework\TestCase;

class UtilsTest extends TestCase
{
    public function testWaitsOnAllPromisesIntoArray(): void
    {
        $e = new \Exception();
        $a = new Promise(function () use (&$a): void { $a->resolve('a'); });
        $b = new Promise(function () use (&$b): void { $b->reject('b'); });
        $c = new Promise(function () use (&$c, $e): void { $c->reject($e); });
        $results = P\Utils::inspectAll([$a, $b, $c]);
        $this->assertSame([
            ['state' => 'fulfilled', 'value' => 'a'],
            ['state' => 'rejected', 'reason' => 'b'],
            ['state' => 'rejected', 'reason' => $e],
        ], $results);
    }

    public function testUnwrapsPromisesWithNoDefaultAndFailure(): void
    {
        $this->expectException(RejectionException::class);

        $promises = [new FulfilledPromise('a'), new Promise()];
        P\Utils::unwrap($promises);
    }

    public function testUnwrapsPromisesWithNoDefault(): void
    {
        $promises = [new FulfilledPromise('a')];
        $this->assertSame(['a'], P\Utils::unwrap($promises));
    }

    public function testUnwrapsPromisesWithKeys(): void
    {
        $promises = [
            'foo' => new FulfilledPromise('a'),
            'bar' => new FulfilledPromise('b'),
        ];
        $this->assertSame([
            'foo' => 'a',
            'bar' => 'b',
        ], P\Utils::unwrap($promises));
    }

    public function testAllAggregatesSortedArray(): void
    {
        $a = new Promise();
        $b = new Promise();
        $c = new Promise();
        $d = P\Utils::all([$a, $b, $c]);
        $b->resolve('b');
        $a->resolve('a');
        $c->resolve('c');
        $d->then(
            function (array $value) use (&$result): void { $result = $value; },
            function ($reason) use (&$result): void { $result = $reason; }
        );
        P\Utils::queue()->run();
        $this->assertSame(['a', 'b', 'c'], $result);
    }

    public function testPromisesDynamicallyAddedToStack(): void
    {
        $promises = new \ArrayIterator();
        $counter = 0;
        $promises['a'] = new FulfilledPromise('a');
        $promises['b'] = $promise = new Promise(function () use (&$promise, &$promises, &$counter): void {
            ++$counter; // Make sure the wait function is called only once
            $promise->resolve('b');
            $promises['c'] = $subPromise = new Promise(function () use (&$subPromise): void {
                $subPromise->resolve('c');
            });
        });
        $result = P\Utils::all($promises, true)->wait();
        $this->assertCount(3, $promises);
        $this->assertCount(3, $result);
        $this->assertSame($result['c'], 'c');
        $this->assertSame(1, $counter);
    }

    public function testAllRecursivelyHandlesRawValues(): void
    {
        $result = P\Utils::all(new \ArrayIterator(['a' => 1]), true)->wait();

        $this->assertSame(['a' => 1], $result);
    }

    public function testAllRecursivelyHandlesGeneratorInput(): void
    {
        $gen = (static function (): \Generator {
            yield 'a' => new FulfilledPromise(1);
            yield 'b' => 2;
        })();

        $result = P\Utils::all($gen, true)->wait();

        $this->assertSame(['a' => 1, 'b' => 2], $result);
    }

    public function testAllRecursivelyIncludesDynamicallyAddedFulfilledPromise(): void
    {
        $promises = new \ArrayIterator();

        $promises['a'] = $promise = new Promise(function () use (&$promise, $promises): void {
            $promise->resolve('a');
            $promises['b'] = new FulfilledPromise('b');
        });

        $result = P\Utils::all($promises, true)->wait();

        $this->assertSame(['a' => 'a', 'b' => 'b'], $result);
    }

    public function testAllRecursivelyIncludesDynamicallyAddedRawValue(): void
    {
        $promises = new \ArrayIterator();

        $promises['a'] = $promise = new Promise(function () use (&$promise, $promises): void {
            $promise->resolve('a');
            $promises['b'] = 'b';
        });

        $result = P\Utils::all($promises, true)->wait();

        $this->assertSame(['a' => 'a', 'b' => 'b'], $result);
    }

    public function testAllRecursivelyRejectsDynamicallyAddedRejectedPromise(): void
    {
        $this->expectException(RejectionException::class);
        $this->expectExceptionMessage('bad');

        $promises = new \ArrayIterator();

        $promises['a'] = $promise = new Promise(function () use (&$promise, $promises): void {
            $promise->resolve('a');
            $promises['b'] = new RejectedPromise('bad');
        });

        P\Utils::all($promises, true)->wait();
    }

    public function testAllLimitsConcurrencyForLazyIterable(): void
    {
        $created = 0;
        $promises = [];

        $iterable = static function () use (&$created, &$promises): \Generator {
            foreach (['a', 'b', 'c', 'd'] as $key) {
                ++$created;
                $promises[$key] = new Promise();

                yield $key => $promises[$key];
            }
        };

        $aggregate = P\Utils::all($iterable(), false, ['concurrency' => 2]);

        $this->assertSame(2, $created);

        $promises['a']->resolve('A');
        P\Utils::queue()->run();

        $this->assertSame(3, $created);

        $promises['b']->resolve('B');
        P\Utils::queue()->run();

        $this->assertSame(4, $created);

        $promises['c']->resolve('C');
        $promises['d']->resolve('D');

        $this->assertSame([
            'a' => 'A',
            'b' => 'B',
            'c' => 'C',
            'd' => 'D',
        ], $aggregate->wait());
    }

    public function testAllRejectsWithConcurrencyConfig(): void
    {
        $created = 0;
        $promises = [];
        $result = null;

        $iterable = static function () use (&$created, &$promises): \Generator {
            foreach (['a', 'b'] as $key) {
                ++$created;
                $promises[$key] = new Promise();

                yield $key => $promises[$key];
            }
        };

        $aggregate = P\Utils::all($iterable(), false, ['concurrency' => 1]);

        $this->assertSame(1, $created);

        $promises['a']->reject('fail');
        P\Utils::queue()->run();

        $aggregate->then(null, function (string $reason) use (&$result): void {
            $result = $reason;
        });
        P\Utils::queue()->run();

        $this->assertSame('fail', $result);
        $this->assertSame(1, $created);
    }

    public function testAllAcceptsCallableConcurrencyConfig(): void
    {
        $pendingCounts = [];
        $promises = [new Promise(), new Promise()];

        $aggregate = P\Utils::all($promises, false, [
            'concurrency' => static function (int $pendingCount) use (&$pendingCounts): int {
                $pendingCounts[] = $pendingCount;

                return 1;
            },
        ]);

        $promises[0]->resolve('a');
        P\Utils::queue()->run();

        $promises[1]->resolve('b');

        $this->assertSame(['a', 'b'], $aggregate->wait());
        $this->assertSame([0, 0], $pendingCounts);
    }

    public function testAllIgnoresCallbackConfigKeys(): void
    {
        $result = P\Utils::all([new FulfilledPromise('a')], false, [
            'fulfilled' => static function (): void {
                throw new \RuntimeException('Should not be called.');
            },
            'rejected' => static function (): void {
                throw new \RuntimeException('Should not be called.');
            },
        ])->wait();

        $this->assertSame(['a'], $result);
    }

    public function testPromisesDynamicallyAddedToStackWithConcurrencyConfig(): void
    {
        $promises = new \ArrayIterator();
        $counter = 0;
        $promises['a'] = new FulfilledPromise('a');
        $promises['b'] = $promise = new Promise(function () use (&$promise, &$promises, &$counter): void {
            ++$counter;
            $promise->resolve('b');
            $promises['c'] = $subPromise = new Promise(function () use (&$subPromise): void {
                $subPromise->resolve('c');
            });
        });

        $result = P\Utils::all($promises, true, ['concurrency' => 1])->wait();

        $this->assertCount(3, $promises);
        $this->assertCount(3, $result);
        $this->assertSame($result['c'], 'c');
        $this->assertSame(1, $counter);
    }

    public function testAllThrowsWhenAnyRejected(): void
    {
        $a = new Promise();
        $b = new Promise();
        $c = new Promise();
        $d = P\Utils::all([$a, $b, $c]);
        $b->resolve('b');
        $a->reject('fail');
        $c->resolve('c');
        $d->then(
            function (array $value) use (&$result): void { $result = $value; },
            function (string $reason) use (&$result): void { $result = $reason; }
        );
        P\Utils::queue()->run();
        $this->assertSame('fail', $result);
    }

    public function testSomeAggregatesSortedArrayWithMax(): void
    {
        $a = new Promise();
        $b = new Promise();
        $c = new Promise();
        $d = P\Utils::some(2, [$a, $b, $c]);
        $b->resolve('b');
        $c->resolve('c');
        $a->resolve('a');
        $d->then(function (array $value) use (&$result): void { $result = $value; });
        P\Utils::queue()->run();
        $this->assertSame(['b', 'c'], $result);
    }

    public function testSomeAggregatesInInputOrderWithUnsortedKeys(): void
    {
        $a = new Promise();
        $b = new Promise();
        $c = new Promise();
        $d = P\Utils::some(2, ['z' => $a, 'y' => $b, 'x' => $c]);
        $c->resolve('c');
        $a->resolve('a');
        $b->resolve('b');
        $d->then(function (array $value) use (&$result): void { $result = $value; });
        P\Utils::queue()->run();
        $this->assertSame(['a', 'c'], $result);
    }

    public function testSomeAggregatesInInputOrderWhenAThenableRunsTheQueue(): void
    {
        $b = new class {
            public function then(?callable $onFulfilled = null, ?callable $onRejected = null): void
            {
                P\Utils::queue()->run();
                $onFulfilled('b');
            }
        };
        $c = new Promise();
        $d = P\Utils::some(2, [new RejectedPromise('a'), $b, $c]);
        $c->resolve('c');
        $this->assertSame(['b', 'c'], $d->wait());
    }

    public function testSomeAggregatesWinnersWithRepeatedKeys(): void
    {
        $gen = (static function (): \Generator {
            yield from ['a', 'b'];
            yield from ['c', 'd'];
        })();
        $d = P\Utils::some(3, $gen);
        $d->then(function (array $value) use (&$result): void { $result = $value; });
        P\Utils::queue()->run();
        $this->assertSame(['a', 'b', 'c'], $result);
    }

    public function testSomeRejectsWhenTooManyRejections(): void
    {
        $a = new Promise();
        $b = new Promise();
        $d = P\Utils::some(2, [$a, $b]);
        $a->reject('bad');
        $b->resolve('good');
        P\Utils::queue()->run();
        $this->assertTrue(P\State::isRejected($d));
        $d->then(null, function (AggregateException $reason) use (&$called): void {
            $called = $reason;
        });
        P\Utils::queue()->run();
        $this->assertInstanceOf(AggregateException::class, $called);
        $this->assertContains('bad', $called->getReason());
    }

    public function testInspectPreservesAggregateExceptionFromSome(): void
    {
        $a = new Promise(function () use (&$a): void { $a->reject('bad'); });
        $b = new Promise(function () use (&$b): void { $b->resolve('good'); });

        $result = P\Utils::inspect(P\Utils::some(2, [$a, $b]));

        $this->assertSame(PromiseInterface::REJECTED, $result['state']);
        $this->assertInstanceOf(AggregateException::class, $result['reason']);
        $this->assertContains('bad', $result['reason']->getReason());
    }

    public function testCanWaitUntilSomeCountIsSatisfied(): void
    {
        $a = new Promise(function () use (&$a): void { $a->resolve('a'); });
        $b = new Promise(function () use (&$b): void { $b->resolve('b'); });
        $c = new Promise(function () use (&$c): void { $c->resolve('c'); });
        $d = P\Utils::some(2, [$a, $b, $c]);
        $this->assertSame(['a', 'b'], $d->wait());
    }

    public function testSomeIncludesValuesAddedBeforeWaiting(): void
    {
        $promises = new \ArrayIterator();
        $d = P\Utils::some(2, $promises);
        $promises[] = 'a';
        $promises[] = 'b';
        $this->assertSame(['a', 'b'], $d->wait());
    }

    public function testThrowsIfImpossibleToWaitForSomeCount(): void
    {
        $this->expectException(AggregateException::class);
        $this->expectExceptionMessage('Not enough promises to fulfill count');

        $a = new Promise(function () use (&$a): void { $a->resolve('a'); });
        $d = P\Utils::some(2, [$a]);
        $d->wait();
    }

    public function testThrowsIfResolvedWithoutCountTotalResults(): void
    {
        $this->expectException(AggregateException::class);
        $this->expectExceptionMessage('Not enough promises to fulfill count');

        $a = new Promise();
        $b = new Promise();
        $d = P\Utils::some(3, [$a, $b]);
        $a->resolve('a');
        $b->resolve('b');
        $d->wait();
    }

    public function testSomeFulfillsWithEmptyArrayForZeroCountWithoutIterating(): void
    {
        $started = false;
        $gen = (static function () use (&$started): \Generator {
            $started = true;
            yield 'a';
        })();
        $d = P\Utils::some(0, $gen);
        $d->then(function (array $value) use (&$result): void { $result = $value; });
        P\Utils::queue()->run();
        $this->assertSame([], $result);
        $this->assertFalse($started);
    }

    public function testAnyReturnsFirstMatch(): void
    {
        $a = new Promise();
        $b = new Promise();
        $c = P\Utils::any([$a, $b]);
        $b->resolve('b');
        $a->resolve('a');
        $c->then(function (string $value) use (&$result): void { $result = $value; });
        P\Utils::queue()->run();
        $this->assertSame('b', $result);
    }

    public function testSettleFulfillsWithFulfilledAndRejected(): void
    {
        $a = new Promise();
        $b = new Promise();
        $c = new Promise();
        $d = P\Utils::settle([$a, $b, $c]);
        $b->resolve('b');
        $c->resolve('c');
        $a->reject('a');
        P\Utils::queue()->run();
        $this->assertTrue(P\State::isFulfilled($d));
        $d->then(function (array $value) use (&$result): void { $result = $value; });
        P\Utils::queue()->run();
        $this->assertSame([
            ['state' => 'rejected', 'reason' => 'a'],
            ['state' => 'fulfilled', 'value' => 'b'],
            ['state' => 'fulfilled', 'value' => 'c'],
        ], $result);
    }

    public function testSettleRecursivelyWaitsOnDynamicallyAddedPendingPromise(): void
    {
        $promises = new \ArrayIterator();
        $waited = false;

        $promises['a'] = $promise = new Promise(function () use (&$promise, $promises, &$waited): void {
            $promise->resolve('a');

            $promises['b'] = $next = new Promise(function () use (&$next, &$waited): void {
                $waited = true;
                $next->resolve('b');
            });
        });

        $result = P\Utils::settle($promises, true)->wait();

        $this->assertTrue($waited);
        $this->assertSame([
            'a' => ['state' => PromiseInterface::FULFILLED, 'value' => 'a'],
            'b' => ['state' => PromiseInterface::FULFILLED, 'value' => 'b'],
        ], $result);
    }

    public function testSettleRecursivelyIncludesDynamicallyAddedFulfilledPromise(): void
    {
        $promises = new \ArrayIterator();

        $promises['a'] = $promise = new Promise(function () use (&$promise, $promises): void {
            $promise->resolve('a');
            $promises['b'] = new FulfilledPromise('b');
        });

        $result = P\Utils::settle($promises, true)->wait();

        $this->assertSame([
            'a' => ['state' => PromiseInterface::FULFILLED, 'value' => 'a'],
            'b' => ['state' => PromiseInterface::FULFILLED, 'value' => 'b'],
        ], $result);
    }

    public function testSettleRecursivelyIncludesDynamicallyAddedRejectedPromise(): void
    {
        $promises = new \ArrayIterator();

        $promises['a'] = $promise = new Promise(function () use (&$promise, $promises): void {
            $promise->resolve('a');
            $promises['b'] = new RejectedPromise('bad');
        });

        $result = P\Utils::settle($promises, true)->wait();

        $this->assertSame([
            'a' => ['state' => PromiseInterface::FULFILLED, 'value' => 'a'],
            'b' => ['state' => PromiseInterface::REJECTED, 'reason' => 'bad'],
        ], $result);
    }

    public function testSettleRecursivelyHandlesRawValues(): void
    {
        $result = P\Utils::settle(new \ArrayIterator(['a' => 1]), true)->wait();

        $this->assertSame([
            'a' => ['state' => PromiseInterface::FULFILLED, 'value' => 1],
        ], $result);
    }

    public function testSettleRecursivelyHandlesGeneratorInput(): void
    {
        $gen = (static function (): \Generator {
            yield 'a' => new FulfilledPromise(1);
            yield 'b' => new RejectedPromise('bad');
        })();

        $result = P\Utils::settle($gen, true)->wait();

        $this->assertSame([
            'a' => ['state' => PromiseInterface::FULFILLED, 'value' => 1],
            'b' => ['state' => PromiseInterface::REJECTED, 'reason' => 'bad'],
        ], $result);
    }

    public function testSettleDoesNotRecurseByDefault(): void
    {
        $promises = new \ArrayIterator();

        $promises['a'] = $promise = new Promise(function () use (&$promise, $promises): void {
            $promise->resolve('a');
            $promises['b'] = new FulfilledPromise('b');
        });

        $result = P\Utils::settle($promises)->wait();

        $this->assertSame([
            'a' => ['state' => PromiseInterface::FULFILLED, 'value' => 'a'],
        ], $result);
    }

    public function testSettleRecursivelyHandlesRepeatedDynamicAdditions(): void
    {
        $promises = new \ArrayIterator();

        $promises['a'] = $first = new Promise(function () use (&$first, $promises): void {
            $first->resolve('a');

            $promises['b'] = $second = new Promise(function () use (&$second, $promises): void {
                $second->resolve('b');
                $promises['c'] = new FulfilledPromise('c');
            });
        });

        $result = P\Utils::settle($promises, true)->wait();

        $this->assertSame([
            'a' => ['state' => PromiseInterface::FULFILLED, 'value' => 'a'],
            'b' => ['state' => PromiseInterface::FULFILLED, 'value' => 'b'],
            'c' => ['state' => PromiseInterface::FULFILLED, 'value' => 'c'],
        ], $result);
    }

    public function testSettleLimitsConcurrencyForLazyIterable(): void
    {
        $created = 0;
        $promises = [];

        $iterable = static function () use (&$created, &$promises): \Generator {
            foreach (['a', 'b', 'c'] as $key) {
                ++$created;
                $promises[$key] = new Promise();

                yield $key => $promises[$key];
            }
        };

        $aggregate = P\Utils::settle($iterable(), false, ['concurrency' => 1]);

        $this->assertSame(1, $created);

        $promises['a']->resolve('A');
        P\Utils::queue()->run();

        $this->assertSame(2, $created);

        $promises['b']->reject('B');
        P\Utils::queue()->run();

        $this->assertSame(3, $created);

        $promises['c']->resolve('C');

        $this->assertSame([
            'a' => ['state' => PromiseInterface::FULFILLED, 'value' => 'A'],
            'b' => ['state' => PromiseInterface::REJECTED, 'reason' => 'B'],
            'c' => ['state' => PromiseInterface::FULFILLED, 'value' => 'C'],
        ], $aggregate->wait());
    }

    public function testSettleIgnoresCallbackConfigKeys(): void
    {
        $result = P\Utils::settle([new FulfilledPromise('a')], false, [
            'fulfilled' => static function (): void {
                throw new \RuntimeException('Should not be called.');
            },
            'rejected' => static function (): void {
                throw new \RuntimeException('Should not be called.');
            },
        ])->wait();

        $this->assertSame([
            ['state' => PromiseInterface::FULFILLED, 'value' => 'a'],
        ], $result);
    }

    public function testSettleRecursivelyHandlesConcurrencyConfig(): void
    {
        $promises = new \ArrayIterator();
        $counter = 0;
        $promises['a'] = new FulfilledPromise('a');
        $promises['b'] = $promise = new Promise(function () use (&$promise, $promises, &$counter): void {
            ++$counter;
            $promise->resolve('b');
            $promises['c'] = $subPromise = new Promise(function () use (&$subPromise): void {
                $subPromise->resolve('c');
            });
        });

        $result = P\Utils::settle($promises, true, ['concurrency' => 1])->wait();

        $this->assertSame(1, $counter);
        $this->assertSame([
            'a' => ['state' => PromiseInterface::FULFILLED, 'value' => 'a'],
            'b' => ['state' => PromiseInterface::FULFILLED, 'value' => 'b'],
            'c' => ['state' => PromiseInterface::FULFILLED, 'value' => 'c'],
        ], $result);
    }

    public function testCanInspectFulfilledPromise(): void
    {
        $p = new FulfilledPromise('foo');
        $this->assertSame([
            'state' => 'fulfilled',
            'value' => 'foo',
        ], P\Utils::inspect($p));
    }

    public function testCanInspectRejectedPromise(): void
    {
        $p = new RejectedPromise('foo');
        $this->assertSame([
            'state' => 'rejected',
            'reason' => 'foo',
        ], P\Utils::inspect($p));
    }

    public function testCanInspectRejectedPromiseWithNormalException(): void
    {
        $e = new \Exception('foo');
        $p = new RejectedPromise($e);
        $this->assertSame([
            'state' => 'rejected',
            'reason' => $e,
        ], P\Utils::inspect($p));
    }

    public function testInspectPreservesRejectionExceptionAsReason(): void
    {
        $reason = new RejectionException('inner');
        $result = P\Utils::inspect(new RejectedPromise($reason));

        $this->assertSame(PromiseInterface::REJECTED, $result['state']);
        $this->assertSame($reason, $result['reason']);
    }

    public function testInspectPreservesCancellationExceptionAsReason(): void
    {
        $promise = new Promise();
        $promise->cancel();

        $result = P\Utils::inspect($promise);

        $this->assertSame(PromiseInterface::REJECTED, $result['state']);
        $this->assertInstanceOf(P\CancellationException::class, $result['reason']);
        $this->assertSame('Promise has been cancelled', $result['reason']->getReason());
    }

    public function testInspectHandlesPromiseResolvedWithRejectedPromise(): void
    {
        $promise = new Promise();
        $promise->resolve(new RejectedPromise('inner'));

        $result = P\Utils::inspect($promise);

        $this->assertSame(PromiseInterface::REJECTED, $result['state']);
        $this->assertSame('inner', $result['reason']);
    }

    public function testInspectReturnsOutcomeOfChainedPromiseWhoseWaitFunctionThrowsAfterSettling(): void
    {
        $p = new Promise(function () use (&$p): void {
            $p->resolve('foo');

            throw new \RuntimeException('bar');
        });

        $this->assertSame([
            'state' => 'fulfilled',
            'value' => 'foo',
        ], P\Utils::inspect($p->then()));
    }

    public function testInspectReturnsOutcomeOfAdoptedPromiseWhoseWaitFunctionThrowsAfterSettling(): void
    {
        $inner = new Promise(function () use (&$inner): void {
            $inner->resolve('foo');

            throw new \RuntimeException('bar');
        });
        $promise = new Promise();
        $promise->resolve($inner);

        $this->assertSame([
            'state' => 'fulfilled',
            'value' => 'foo',
        ], P\Utils::inspect($promise));
    }

    public function testReturnsTrampoline(): void
    {
        $this->assertInstanceOf(TaskQueue::class, P\Utils::queue());
        $this->assertSame(P\Utils::queue(), P\Utils::queue());
    }

    public function testCanScheduleThunk(): void
    {
        $tramp = P\Utils::queue();
        $promise = P\Utils::task(function (): string { return 'Hi!'; });
        $c = null;
        $promise->then(function (string $v) use (&$c): void { $c = $v; });
        $this->assertNull($c);
        $tramp->run();
        $this->assertSame('Hi!', $c);
    }

    public function testCanScheduleThunkWithRejection(): void
    {
        $tramp = P\Utils::queue();
        $promise = P\Utils::task(function (): void { throw new \Exception('Hi!'); });
        $c = null;
        $promise->otherwise(function (\Exception $v) use (&$c): void { $c = $v; });
        $this->assertNull($c);
        $tramp->run();
        $this->assertSame('Hi!', $c->getMessage());
    }

    public function testCanScheduleThunkWithWait(): void
    {
        $tramp = P\Utils::queue();
        $promise = P\Utils::task(function (): string { return 'a'; });
        $this->assertSame('a', $promise->wait());
        $tramp->run();
    }

    public function testDoesNotRunThunkOfPromiseAdoptingAnotherPromise(): void
    {
        $called = false;
        $promise = P\Utils::task(function () use (&$called): void { $called = true; });
        $promise->resolve(new Promise());
        P\Utils::queue()->run();
        $this->assertFalse($called);
    }

    public function testYieldsFromCoroutine(): void
    {
        $promise = P\Coroutine::of(function (): \Generator {
            $value = (yield new FulfilledPromise('a'));
            yield $value.'b';
        });
        $promise->then(function (string $value) use (&$result): void { $result = $value; });
        P\Utils::queue()->run();
        $this->assertSame('ab', $result);
    }

    public function testCanCatchExceptionsInCoroutine(): void
    {
        $promise = P\Coroutine::of(function (): \Generator {
            try {
                yield new RejectedPromise('a');
                $this->fail('Should have thrown into the coroutine!');
            } catch (RejectionException $e) {
                $value = (yield new FulfilledPromise($e->getReason()));
                yield $value.'b';
            }
        });
        $promise->then(function (string $value) use (&$result): void { $result = $value; });
        P\Utils::queue()->run();
        $this->assertTrue(P\State::isFulfilled($promise));
        $this->assertSame('ab', $result);
    }

    /**
     * @dataProvider rejectsParentExceptionProvider
     */
    public function testRejectsParentExceptionWhenException(PromiseInterface $promise): void
    {
        $promise->then(
            function (): void { $this->fail(); },
            function (\Exception $reason) use (&$result): void { $result = $reason; }
        );
        P\Utils::queue()->run();
        $this->assertInstanceOf(\Exception::class, $result);
        $this->assertSame('a', $result->getMessage());
    }

    public static function rejectsParentExceptionProvider(): array
    {
        return [
            [P\Coroutine::of(function (): \Generator {
                yield new FulfilledPromise(0);
                throw new \Exception('a');
            })],
            [P\Coroutine::of(function (): \Generator {
                throw new \Exception('a');
                yield new FulfilledPromise(0);
            })],
        ];
    }

    public function testCanRejectFromRejectionCallback(): void
    {
        $promise = P\Coroutine::of(function (): \Generator {
            yield new FulfilledPromise(0);
            yield new RejectedPromise('no!');
        });
        $promise->then(
            function (): void { $this->fail(); },
            function (RejectionException $reason) use (&$result): void { $result = $reason; }
        );
        P\Utils::queue()->run();
        $this->assertInstanceOf(RejectionException::class, $result);
        $this->assertSame('no!', $result->getReason());
    }

    public function testCanAsyncReject(): void
    {
        $rej = new Promise();
        $promise = P\Coroutine::of(function () use ($rej): \Generator {
            yield new FulfilledPromise(0);
            yield $rej;
        });
        $promise->then(
            function (): void { $this->fail(); },
            function (RejectionException $reason) use (&$result): void { $result = $reason; }
        );
        $rej->reject('no!');
        P\Utils::queue()->run();
        $this->assertInstanceOf(RejectionException::class, $result);
        $this->assertSame('no!', $result->getReason());
    }

    public function testCanCatchAndThrowOtherException(): void
    {
        $promise = P\Coroutine::of(function (): \Generator {
            try {
                yield new RejectedPromise('a');
                $this->fail('Should have thrown into the coroutine!');
            } catch (RejectionException $e) {
                throw new \Exception('foo');
            }
        });
        $promise->otherwise(function (\Exception $value) use (&$result): void { $result = $value; });
        P\Utils::queue()->run();
        $this->assertTrue(P\State::isRejected($promise));
        $this->assertStringContainsString('foo', $result->getMessage());
    }

    public function testCanCatchAndYieldOtherException(): void
    {
        $promise = P\Coroutine::of(function (): \Generator {
            try {
                yield new RejectedPromise('a');
                $this->fail('Should have thrown into the coroutine!');
            } catch (RejectionException $e) {
                yield new RejectedPromise('foo');
            }
        });
        $promise->otherwise(function (RejectionException $value) use (&$result): void { $result = $value; });
        P\Utils::queue()->run();
        $this->assertTrue(P\State::isRejected($promise));
        $this->assertStringContainsString('foo', $result->getMessage());
    }

    public function createLotsOfSynchronousPromise(): PromiseInterface
    {
        return P\Coroutine::of(function (): \Generator {
            $value = 0;
            for ($i = 0; $i < 1000; ++$i) {
                $value = (yield new FulfilledPromise($i));
            }
            yield $value;
        });
    }

    public function testLotsOfSynchronousDoesNotBlowStack(): void
    {
        $promise = $this->createLotsOfSynchronousPromise();
        $promise->then(function (int $v) use (&$r): void { $r = $v; });
        P\Utils::queue()->run();
        $this->assertSame(999, $r);
    }

    public function testLotsOfSynchronousWaitDoesNotBlowStack(): void
    {
        $promise = $this->createLotsOfSynchronousPromise();
        $promise->then(function (int $v) use (&$r): void { $r = $v; });
        $this->assertSame(999, $promise->wait());
        $this->assertSame(999, $r);
    }

    private function createLotsOfFlappingPromise(): PromiseInterface
    {
        return P\Coroutine::of(function (): \Generator {
            $value = 0;
            for ($i = 0; $i < 1000; ++$i) {
                try {
                    if ($i % 2) {
                        $value = (yield new FulfilledPromise($i));
                    } else {
                        $value = (yield new RejectedPromise($i));
                    }
                } catch (\Exception $e) {
                    $value = (yield new FulfilledPromise($i));
                }
            }
            yield $value;
        });
    }

    public function testLotsOfTryCatchingDoesNotBlowStack(): void
    {
        $promise = $this->createLotsOfFlappingPromise();
        $promise->then(function (int $v) use (&$r): void { $r = $v; });
        P\Utils::queue()->run();
        $this->assertSame(999, $r);
    }

    public function testLotsOfTryCatchingWaitingDoesNotBlowStack(): void
    {
        $promise = $this->createLotsOfFlappingPromise();
        $promise->then(function (int $v) use (&$r): void { $r = $v; });
        $this->assertSame(999, $promise->wait());
        $this->assertSame(999, $r);
    }

    public function testAsyncPromisesWithCorrectlyYieldedValues(): void
    {
        $promises = [
            new Promise(),
            new Promise(),
            new Promise(),
        ];

        eval('
        $promise = \GuzzleHttp\Promise\Coroutine::of(function () use ($promises): \Generator {
            $value = null;
            $this->assertSame(\'skip\', (yield new \GuzzleHttp\Promise\FulfilledPromise(\'skip\')));
            foreach ($promises as $idx => $p) {
                $value = (yield $p);
                $this->assertSame($idx, $value);
                $this->assertSame(\'skip\', (yield new \GuzzleHttp\Promise\FulfilledPromise(\'skip\')));
            }
            $this->assertSame(\'skip\', (yield new \GuzzleHttp\Promise\FulfilledPromise(\'skip\')));
            yield $value;
        });
');

        $promises[0]->resolve(0);
        $promises[1]->resolve(1);
        $promises[2]->resolve(2);

        $promise->then(function (int $v) use (&$r): void { $r = $v; });
        P\Utils::queue()->run();
        $this->assertSame(2, $r);
    }

    public function testYieldFinalWaitablePromise(): void
    {
        $p1 = new Promise(function () use (&$p1): void {
            $p1->resolve('skip me');
        });
        $p2 = new Promise(function () use (&$p2): void {
            $p2->resolve('hello!');
        });
        $co = P\Coroutine::of(function () use ($p1, $p2): \Generator {
            yield $p1;
            yield $p2;
        });
        P\Utils::queue()->run();
        $this->assertSame('hello!', $co->wait());
    }

    public function testCanYieldFinalPendingPromise(): void
    {
        $p1 = new Promise();
        $p2 = new Promise();
        $co = P\Coroutine::of(function () use ($p1, $p2): \Generator {
            yield $p1;
            yield $p2;
        });
        $p1->resolve('a');
        $p2->resolve('b');
        $co->then(function (string $value) use (&$result): void { $result = $value; });
        P\Utils::queue()->run();
        $this->assertSame('b', $result);
    }

    public function testCanNestYieldsAndFailures(): void
    {
        $p1 = new Promise();
        $p2 = new Promise();
        $p3 = new Promise();
        $p4 = new Promise();
        $p5 = new Promise();
        $co = P\Coroutine::of(function () use ($p1, $p2, $p3, $p4, $p5): \Generator {
            try {
                yield $p1;
            } catch (\Exception $e) {
                yield $p2;
                try {
                    yield $p3;
                    yield $p4;
                } catch (\Exception $e) {
                    yield $p5;
                }
            }
        });
        $p1->reject('a');
        $p2->resolve('b');
        $p3->resolve('c');
        $p4->reject('d');
        $p5->resolve('e');
        $co->then(function (string $value) use (&$result): void { $result = $value; });
        P\Utils::queue()->run();
        $this->assertSame('e', $result);
    }

    public function testCanYieldErrorsAndSuccessesWithoutRecursion(): void
    {
        $promises = [];
        for ($i = 0; $i < 20; ++$i) {
            $promises[] = new Promise();
        }

        $co = P\Coroutine::of(function () use ($promises): \Generator {
            for ($i = 0; $i < 20; $i += 4) {
                try {
                    yield $promises[$i];
                    yield $promises[$i + 1];
                } catch (\Exception $e) {
                    yield $promises[$i + 2];
                    yield $promises[$i + 3];
                }
            }
        });

        for ($i = 0; $i < 20; $i += 4) {
            $promises[$i]->resolve($i);
            $promises[$i + 1]->reject($i + 1);
            $promises[$i + 2]->resolve($i + 2);
            $promises[$i + 3]->resolve($i + 3);
        }

        $co->then(function (int $value) use (&$result): void { $result = $value; });
        P\Utils::queue()->run();
        $this->assertSame(19, $result);
    }

    public function testCanWaitOnPromiseAfterFulfilled(): void
    {
        $f = function (): Promise {
            static $i = 0;
            ++$i;

            return $p = new Promise(function () use (&$p, $i): void {
                $p->resolve($i.'-bar');
            });
        };

        $promises = [];
        for ($i = 0; $i < 20; ++$i) {
            $promises[] = $f();
        }

        $p = P\Coroutine::of(function () use ($promises): \Generator {
            yield new FulfilledPromise('foo!');
            foreach ($promises as $promise) {
                yield $promise;
            }
        });

        $this->assertSame('20-bar', $p->wait());
    }

    public function testCanWaitOnErroredPromises(): void
    {
        $p1 = new Promise(function () use (&$p1): void { $p1->reject('a'); });
        $p2 = new Promise(function () use (&$p2): void { $p2->resolve('b'); });
        $p3 = new Promise(function () use (&$p3): void { $p3->resolve('c'); });
        $p4 = new Promise(function () use (&$p4): void { $p4->reject('d'); });
        $p5 = new Promise(function () use (&$p5): void { $p5->resolve('e'); });
        $p6 = new Promise(function () use (&$p6): void { $p6->reject('f'); });

        $co = P\Coroutine::of(function () use ($p1, $p2, $p3, $p4, $p5, $p6): \Generator {
            try {
                yield $p1;
            } catch (\Exception $e) {
                yield $p2;
                try {
                    yield $p3;
                    yield $p4;
                } catch (\Exception $e) {
                    yield $p5;
                    yield $p6;
                }
            }
        });

        $res = P\Utils::inspect($co);
        $this->assertInstanceOf(RejectionException::class, $res['reason']);
        $this->assertSame('f', $res['reason']->getReason());
    }

    public function testCoroutineOtherwiseIntegrationTest(): void
    {
        $a = new Promise();
        $b = new Promise();
        $promise = P\Coroutine::of(function () use ($a, $b): \Generator {
            // Execute the pool of commands concurrently, and process errors.
            yield $a;
            yield $b;
        })->otherwise(function (\Exception $e): void {
            // Throw errors from the operations as a specific Multipart error.
            throw new \OutOfBoundsException('a', 0, $e);
        });
        $a->resolve('a');
        $b->reject('b');
        $reason = P\Utils::inspect($promise)['reason'];
        $this->assertInstanceOf(\OutOfBoundsException::class, $reason);
        $this->assertInstanceOf(RejectionException::class, $reason->getPrevious());
    }

    public function testIgnoresResultOfTaskThatCancelsItsPromise(): void
    {
        $p = P\Utils::task(function () use (&$p): string {
            $p->cancel();

            return 'a';
        });
        P\Utils::queue()->run();
        $this->assertTrue(P\State::isRejected($p));
    }

    public function testCanManuallySettleTaskQueueGeneratedPromises(): void
    {
        $p1 = P\Utils::task(function (): string { return 'a'; });
        $p2 = P\Utils::task(function (): string { return 'b'; });
        $p3 = P\Utils::task(function (): string { return 'c'; });

        $p1->cancel();
        $p2->resolve('b2');

        $results = P\Utils::inspectAll([$p1, $p2, $p3]);

        $this->assertSame(PromiseInterface::REJECTED, $results[0]['state']);
        $this->assertInstanceOf(P\CancellationException::class, $results[0]['reason']);
        $this->assertSame('Promise has been cancelled', $results[0]['reason']->getReason());
        $this->assertSame(['state' => 'fulfilled', 'value' => 'b2'], $results[1]);
        $this->assertSame(['state' => 'fulfilled', 'value' => 'c'], $results[2]);
    }
}
