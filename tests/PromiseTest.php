<?php

declare(strict_types=1);

namespace GuzzleHttp\Promise\Tests;

use GuzzleHttp\Promise as P;
use GuzzleHttp\Promise\CancellationException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Promise\RejectionException;
use PHPUnit\Framework\TestCase;

/**
 * @covers \GuzzleHttp\Promise\Promise
 */
class PromiseTest extends TestCase
{
    public function testCannotResolveNonPendingPromise(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The promise is already fulfilled');

        $p = new Promise();
        $p->resolve('foo');
        $p->resolve('bar');
        $this->assertSame('foo', $p->wait());
    }

    public function testCanResolveWithSameValue(): void
    {
        $p = new Promise();
        $p->resolve('foo');
        $p->resolve('foo');
        $this->assertSame('foo', $p->wait());
    }

    public function testCanResolveWithoutValue(): void
    {
        $p = new Promise();
        $p->resolve();

        $this->assertTrue(P\State::isFulfilled($p));
        $this->assertNull($p->wait());
    }

    public function testCanResolveWithoutValueRepeatedly(): void
    {
        $p = new Promise();
        $p->resolve();
        $p->resolve(null);

        $this->assertNull($p->wait());
    }

    public function testCannotRejectNonPendingPromise(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cannot change a fulfilled promise to rejected');

        $p = new Promise();
        $p->resolve('foo');
        $p->reject('bar');
        $this->assertSame('foo', $p->wait());
    }

    public function testCanRejectWithSameValue(): void
    {
        $p = new Promise();
        $p->reject('foo');
        $p->reject('foo');
        $this->assertTrue(P\State::isRejected($p));
    }

    public function testCannotRejectResolveWithSameValue(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cannot change a fulfilled promise to rejected');

        $p = new Promise();
        $p->resolve('foo');
        $p->reject('foo');
    }

    public function testInvokesWaitFunction(): void
    {
        $p = new Promise(function () use (&$p): void {
            $p->resolve('10');
        });
        $this->assertSame('10', $p->wait());
    }

    public function testRejectsAndThrowsWhenWaitFailsToResolve(): void
    {
        $this->expectException(RejectionException::class);
        $this->expectExceptionMessage('The promise was rejected with reason: Invoking the wait callback did not resolve the promise');

        $p = new Promise(function (): void {});
        $p->wait();
    }

    public function testThrowsWhenUnwrapIsRejectedWithNonException(): void
    {
        $this->expectException(RejectionException::class);
        $this->expectExceptionMessage('The promise was rejected with reason: foo');

        $p = new Promise(function () use (&$p): void {
            $p->reject('foo');
        });
        $p->wait();
    }

    public function testThrowsWhenUnwrapIsRejectedWithException(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('foo');

        $e = new \UnexpectedValueException('foo');
        $p = new Promise(function () use (&$p, $e): void {
            $p->reject($e);
        });
        $p->wait();
    }

    public function testThrowsWhenUnwrapIsRejectedWithError(): void
    {
        $error = new \Error('foo');
        $p = new Promise(function () use (&$p, $error): void {
            $p->reject($error);
        });

        try {
            $p->wait();
            $this->fail('Expected Error');
        } catch (\Error $e) {
            $this->assertSame($error, $e);
        }
    }

    public function testDoesNotUnwrapExceptionsWhenDisabled(): void
    {
        $p = new Promise(function () use (&$p): void {
            $p->reject('foo');
        });
        $this->assertTrue(P\State::isPending($p));
        $p->wait(false);
        $this->assertTrue(P\State::isRejected($p));
    }

    public function testRejectsSelfWhenWaitThrows(): void
    {
        $e = new \UnexpectedValueException('foo');
        $p = new Promise(function () use ($e): void {
            throw $e;
        });
        try {
            $p->wait();
            $this->fail();
        } catch (\UnexpectedValueException $e) {
            $this->assertTrue(P\State::isRejected($p));
        }
    }

    public function testRejectsSelfWhenWaitThrowsError(): void
    {
        $error = new \Error('foo');
        $p = new Promise(function () use ($error): void {
            throw $error;
        });

        try {
            $p->wait();
            $this->fail('Expected Error');
        } catch (\Error $e) {
            $this->assertSame($error, $e);
            $this->assertTrue(P\State::isRejected($p));
        }
    }

    public function testWaitsOnNestedPromises(): void
    {
        $p = new Promise(function () use (&$p): void {
            $p->resolve('_');
        });
        $p2 = new Promise(function () use (&$p2): void {
            $p2->resolve('foo');
        });
        $p3 = $p->then(function () use ($p2): PromiseInterface {
            return $p2;
        });
        $this->assertSame('foo', $p3->wait());
    }

    public function testThrowsWhenWaitingOnPromiseWithNoWaitFunction(): void
    {
        $this->expectException(RejectionException::class);

        $p = new Promise();
        $p->wait();
    }

    public function testThrowsWaitExceptionAfterPromiseIsResolved(): void
    {
        $p = new Promise(function () use (&$p): void {
            $p->reject('Foo!');
            throw new \Exception('Bar?');
        });

        try {
            $p->wait();
            $this->fail();
        } catch (\Exception $e) {
            $this->assertSame('Bar?', $e->getMessage());
        }
    }

    public function testGetsActualWaitValueFromThen(): void
    {
        $p = new Promise(function () use (&$p): void {
            $p->reject('Foo!');
        });
        $p2 = $p->then(null, function (string $reason): PromiseInterface {
            return new RejectedPromise([$reason]);
        });

        try {
            $p2->wait();
            $this->fail('Should have thrown');
        } catch (RejectionException $e) {
            $this->assertSame(['Foo!'], $e->getReason());
        }
    }

    public function testWaitBehaviorIsBasedOnLastPromiseInChain(): void
    {
        $p3 = new Promise(function () use (&$p3): void {
            $p3->resolve('Whoop');
        });
        $p2 = new Promise(function () use (&$p2, $p3): void {
            $p2->reject($p3);
        });
        $p = new Promise(function () use (&$p, $p2): void {
            $p->reject($p2);
        });
        $this->assertSame('Whoop', $p->wait());
    }

    public function testWaitsOnAPromiseChainEvenWhenNotUnwrapped(): void
    {
        $p2 = new Promise(function () use (&$p2): void {
            $p2->reject('Fail');
        });
        $p = new Promise(function () use ($p2, &$p): void {
            $p->resolve($p2);
        });
        $p->wait(false);
        $this->assertTrue(P\State::isRejected($p2));
    }

    public function testKeepsWaitListsShortInChainOfPromises(): void
    {
        $longest = 0;
        $p = new Promise();
        for ($i = 0; $i < 2100; ++$i) {
            $p = $p->then();
            $waitList = PropertyHelper::get($p, 'waitList');
            $longest = max($longest, count($waitList), is_array($waitList[0]) ? count($waitList[0]) : 0);
        }

        $this->assertSame(32, $longest);
    }

    public function testWaitsOnEveryPromiseInChainOfPromises(): void
    {
        $waited = $inner = [];
        $chain = [$p = new Promise()];
        for ($i = 0; $i < 2000; ++$i) {
            $chain[] = $p = $p->then();
        }
        array_pop($chain);
        foreach ($chain as $i => $promise) {
            $inner[$i] = new Promise(function () use (&$waited, &$inner, $i): void {
                $waited[] = $i;
                $inner[$i]->resolve($i);
            });
            $promise->resolve($inner[$i]);
        }

        $this->assertSame(1999, $p->wait());
        $this->assertSame(range(0, 1999), $waited);
    }

    public function testCannotCancelNonPending(): void
    {
        $p = new Promise();
        $p->resolve('foo');
        $p->cancel();
        $this->assertTrue(P\State::isFulfilled($p));
    }

    public function testCancelsPromiseWhenNoCancelFunction(): void
    {
        $this->expectException(CancellationException::class);

        $p = new Promise();
        $p->cancel();
        $this->assertTrue(P\State::isRejected($p));
        $p->wait();
    }

    public function testCancelsPromiseWithCancelFunction(): void
    {
        $called = false;
        $p = new Promise(null, function () use (&$called): void {
            $called = true;
        });
        $p->cancel();
        $this->assertTrue(P\State::isRejected($p));
        $this->assertTrue($called);
    }

    public function testCancelsUppermostPendingPromise(): void
    {
        $called = false;
        $p1 = new Promise(null, function () use (&$called): void {
            $called = true;
        });
        $p2 = $p1->then(function (): void {});
        $p3 = $p2->then(function (): void {});
        $p4 = $p3->then(function (): void {});
        $p3->cancel();
        $this->assertTrue(P\State::isRejected($p1));
        $this->assertTrue(P\State::isRejected($p2));
        $this->assertTrue(P\State::isRejected($p3));
        $this->assertTrue(P\State::isPending($p4));
        $this->assertTrue($called);

        try {
            $p3->wait();
            $this->fail();
        } catch (CancellationException $e) {
            $this->assertStringContainsString('cancelled', $e->getMessage());
        }

        try {
            $p4->wait();
            $this->fail();
        } catch (CancellationException $e) {
            $this->assertStringContainsString('cancelled', $e->getMessage());
        }

        $this->assertTrue(P\State::isRejected($p4));
    }

    public function testCancelsChildPromises(): void
    {
        $called1 = $called2 = $called3 = false;
        $p1 = new Promise(null, function () use (&$called1): void {
            $called1 = true;
        });
        $p2 = new Promise(null, function () use (&$called2): void {
            $called2 = true;
        });
        $p3 = new Promise(null, function () use (&$called3): void {
            $called3 = true;
        });
        $p4 = $p2->then(function () use ($p3): PromiseInterface {
            return $p3;
        });
        $p5 = $p4->then(function (): void {
            $this->fail();
        });
        $p4->cancel();
        $this->assertTrue(P\State::isPending($p1));
        $this->assertTrue(P\State::isRejected($p2));
        $this->assertTrue(P\State::isPending($p3));
        $this->assertTrue(P\State::isRejected($p4));
        $this->assertTrue(P\State::isPending($p5));
        $this->assertFalse($called1);
        $this->assertTrue($called2);
        $this->assertFalse($called3);
    }

    public function testCancelsParentThatOverridesCancel(): void
    {
        $p1 = new class extends Promise {
            public $cancelled = false;

            public function cancel(): void
            {
                $this->cancelled = true;
                parent::cancel();
            }
        };
        $p2 = $p1->then();
        $p2->cancel();
        $this->assertTrue($p1->cancelled);
        $this->assertTrue(P\State::isRejected($p1));
        $this->assertTrue(P\State::isRejected($p2));
    }

    public function testDoesNotGrowStackWhenCancellingChainOfPromises(): void
    {
        $depths = [];
        foreach ([1, 100] as $length) {
            $p = new Promise(null, function () use (&$depths): void {
                $depths[] = count(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS));
            });
            for ($i = 0; $i < $length; ++$i) {
                $p = $p->then();
            }
            $p->cancel();
        }

        $this->assertCount(2, $depths);
        $this->assertSame($depths[0], $depths[1]);
    }

    public function testIgnoresResultOfHandlerThatCancelsItsPromise(): void
    {
        $this->expectException(CancellationException::class);

        $p1 = new Promise();
        $p2 = $p1->then(function () use (&$p2): string {
            $p2->cancel();

            return 'foo';
        });
        $p1->resolve('bar');
        P\Utils::queue()->run();
        $p2->wait();
    }

    public function testIgnoresExceptionOfHandlerThatFulfillsItsPromise(): void
    {
        $p1 = new Promise();
        $p2 = $p1->then(function () use (&$p2): void {
            $p2->resolve('foo');

            throw new \Exception('bar');
        });
        $p1->resolve('baz');
        P\Utils::queue()->run();
        $this->assertSame('foo', $p2->wait());
    }

    public function testRejectsPromiseWhenCancelFails(): void
    {
        $called = false;
        $p = new Promise(null, function () use (&$called): void {
            $called = true;
            throw new \Exception('e');
        });
        $p->cancel();
        $this->assertTrue(P\State::isRejected($p));
        $this->assertTrue($called);
        try {
            $p->wait();
            $this->fail();
        } catch (\Exception $e) {
            $this->assertSame('e', $e->getMessage());
        }
    }

    public function testRejectsChildWhenCancelFunctionThrowsAfterSettling(): void
    {
        $p1 = new Promise(null, function () use (&$p1): void {
            $p1->resolve('foo');
            throw new \Exception('e');
        });
        $p2 = $p1->then();
        $p2->cancel();
        $this->assertSame('foo', $p1->wait());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cannot change a fulfilled promise to rejected');

        $p2->wait();
    }

    public function testThrowsWhenCancelFunctionThrowsAfterSettling(): void
    {
        $p = new Promise(null, function () use (&$p): void {
            $p->resolve('foo');
            throw new \Exception('e');
        });

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cannot change a fulfilled promise to rejected');

        $p->cancel();
    }

    public function testCreatesPromiseWhenFulfilledAfterThen(): void
    {
        $p = new Promise();
        $carry = null;
        $p2 = $p->then(function (string $v) use (&$carry): void {
            $carry = $v;
        });
        $this->assertNotSame($p, $p2);
        $p->resolve('foo');
        P\Utils::queue()->run();

        $this->assertSame('foo', $carry);
    }

    public function testResolveWithoutValueNotifiesCallbacksWithNull(): void
    {
        $p = new Promise();
        $called = false;
        $received = 'not called';

        $p->then(function ($value) use (&$called, &$received): void {
            $called = true;
            $received = $value;
        });

        $p->resolve();
        P\Utils::queue()->run();

        $this->assertTrue($called);
        $this->assertNull($received);
    }

    public function testCreatesPromiseWhenFulfilledBeforeThen(): void
    {
        $p = new Promise();
        $p->resolve('foo');
        $carry = null;
        $p2 = $p->then(function (string $v) use (&$carry): void {
            $carry = $v;
        });
        $this->assertNotSame($p, $p2);
        $this->assertNull($carry);
        P\Utils::queue()->run();
        $this->assertSame('foo', $carry);
    }

    public function testResolveWithoutValueBeforeThenNotifiesCallbackWithNull(): void
    {
        $p = new Promise();
        $p->resolve();
        $called = false;
        $received = 'not called';

        $p->then(function ($value) use (&$called, &$received): void {
            $called = true;
            $received = $value;
        });

        P\Utils::queue()->run();

        $this->assertTrue($called);
        $this->assertNull($received);
    }

    public function testCreatesPromiseWhenFulfilledWithNoCallback(): void
    {
        $p = new Promise();
        $p->resolve('foo');
        $p2 = $p->then();
        $this->assertNotSame($p, $p2);
        $this->assertInstanceOf(FulfilledPromise::class, $p2);
    }

    public function testCreatesPromiseWhenRejectedAfterThen(): void
    {
        $p = new Promise();
        $carry = null;
        $p2 = $p->then(null, function (string $v) use (&$carry): void {
            $carry = $v;
        });
        $this->assertNotSame($p, $p2);
        $p->reject('foo');
        P\Utils::queue()->run();
        $this->assertSame('foo', $carry);
    }

    public function testCreatesPromiseWhenRejectedBeforeThen(): void
    {
        $p = new Promise();
        $p->reject('foo');
        $carry = null;
        $p2 = $p->then(null, function (string $v) use (&$carry): void {
            $carry = $v;
        });
        $this->assertNotSame($p, $p2);
        $this->assertNull($carry);
        P\Utils::queue()->run();
        $this->assertSame('foo', $carry);
    }

    public function testForwardsRejectedPromiseWhenResolvedBeforeThen(): void
    {
        $p = new Promise();
        $p->resolve(new RejectedPromise('inner'));

        $result = null;
        $p->then(null, function (string $reason) use (&$result): void {
            $result = $reason;
        });

        P\Utils::queue()->run();
        $this->assertSame('inner', $result);
    }

    public function testCreatesPromiseWhenRejectedWithNoCallback(): void
    {
        $p = new Promise();
        $p->reject('foo');
        $p2 = $p->then();
        $this->assertNotSame($p, $p2);
        $this->assertInstanceOf(RejectedPromise::class, $p2);
    }

    public function testInvokesWaitFnsForThens(): void
    {
        $p = new Promise(function () use (&$p): void {
            $p->resolve('a');
        });
        $p2 = $p
            ->then(function (string $v): string {
                return $v.'-1-';
            })
            ->then(function (string $v): string {
                return $v.'2';
            });
        $this->assertSame('a-1-2', $p2->wait());
    }

    public function testStacksThenWaitFunctions(): void
    {
        $p1 = new Promise(function () use (&$p1): void {
            $p1->resolve('a');
        });
        $p2 = new Promise(function () use (&$p2): void {
            $p2->resolve('b');
        });
        $p3 = new Promise(function () use (&$p3): void {
            $p3->resolve('c');
        });
        $p4 = $p1
            ->then(function () use ($p2): PromiseInterface {
                return $p2;
            })
            ->then(function () use ($p3): PromiseInterface {
                return $p3;
            });
        $this->assertSame('c', $p4->wait());
    }

    public function testForwardsFulfilledDownChainBetweenGaps(): void
    {
        $p = new Promise();
        $r = $r2 = null;
        $p->then(null, null)
            ->then(function (string $v) use (&$r): string {
                $r = $v;

                return $v.'2';
            })
            ->then(function (string $v) use (&$r2): void {
                $r2 = $v;
            });
        $p->resolve('foo');
        P\Utils::queue()->run();
        $this->assertSame('foo', $r);
        $this->assertSame('foo2', $r2);
    }

    public function testForwardsRejectedPromisesDownChainBetweenGaps(): void
    {
        $p = new Promise();
        $r = $r2 = null;
        $p->then(null, null)
            ->then(null, function (string $v) use (&$r): string {
                $r = $v;

                return $v.'2';
            })
            ->then(function (string $v) use (&$r2): void {
                $r2 = $v;
            });
        $p->reject('foo');
        P\Utils::queue()->run();
        $this->assertSame('foo', $r);
        $this->assertSame('foo2', $r2);
    }

    public function testForwardsThrownPromisesDownChainBetweenGaps(): void
    {
        $e = new \Exception();
        $p = new Promise();
        $r = $r2 = null;
        $p->then(null, null)
            ->then(null, function (string $v) use (&$r, $e): void {
                $r = $v;
                throw $e;
            })
            ->then(
                null,
                function (\Exception $v) use (&$r2): void {
                    $r2 = $v;
                }
            );
        $p->reject('foo');
        P\Utils::queue()->run();
        $this->assertSame('foo', $r);
        $this->assertSame($e, $r2);
    }

    public function testForwardsReturnedRejectedPromisesDownChainBetweenGaps(): void
    {
        $p = new Promise();
        $rejected = new RejectedPromise('bar');
        $r = $r2 = null;
        $p->then(null, null)
            ->then(null, function (string $v) use (&$r, $rejected): PromiseInterface {
                $r = $v;

                return $rejected;
            })
            ->then(
                null,
                function (string $v) use (&$r2): void {
                    $r2 = $v;
                }
            );
        $p->reject('foo');
        P\Utils::queue()->run();
        $this->assertSame('foo', $r);
        $this->assertSame('bar', $r2);
        try {
            $p->wait();
        } catch (RejectionException $e) {
            $this->assertSame('foo', $e->getReason());
        }
    }

    public function testForwardsHandlersToNextPromise(): void
    {
        $p = new Promise();
        $p2 = new Promise();
        $resolved = null;
        $p
            ->then(function (string $v) use ($p2): PromiseInterface {
                return $p2;
            })
            ->then(function (string $value) use (&$resolved): void {
                $resolved = $value;
            });
        $p->resolve('a');
        $p2->resolve('b');
        P\Utils::queue()->run();
        $this->assertSame('b', $resolved);
    }

    public function testRemovesReferenceFromChildWhenParentWaitedUpon(): void
    {
        $r = null;
        $p = new Promise(function () use (&$p): void {
            $p->resolve('a');
        });
        $p2 = new Promise(function () use (&$p2): void {
            $p2->resolve('b');
        });
        $pb = $p->then(
            function (string $v) use ($p2, &$r): PromiseInterface {
                $r = $v;

                return $p2;
            }
        )
            ->then(function (string $v): string {
                return $v.'.';
            });
        $this->assertSame('a', $p->wait());
        $this->assertSame('b', $p2->wait());
        $this->assertSame('b.', $pb->wait());
        $this->assertSame('a', $r);
    }

    public function testForwardsHandlersWhenFulfilledPromiseIsReturned(): void
    {
        $res = [];
        $p = new Promise();
        $p2 = new Promise();
        $p2->resolve('foo');
        $p2->then(function (string $v) use (&$res): void {
            $res[] = 'A:'.$v;
        });
        // $res is A:foo
        $p
            ->then(function () use ($p2, &$res): PromiseInterface {
                $res[] = 'B';

                return $p2;
            })
            ->then(function (string $v) use (&$res): void {
                $res[] = 'C:'.$v;
            });
        $p->resolve('a');
        $p->then(function (string $v) use (&$res): void {
            $res[] = 'D:'.$v;
        });
        P\Utils::queue()->run();
        $this->assertSame(['A:foo', 'B', 'D:a', 'C:foo'], $res);
    }

    public function testForwardsHandlersWhenRejectedPromiseIsReturned(): void
    {
        $res = [];
        $p = new Promise();
        $p2 = new Promise();
        $p2->reject('foo');
        $p2->then(null, function (string $v) use (&$res): void {
            $res[] = 'A:'.$v;
        });
        $p->then(null, function () use ($p2, &$res): PromiseInterface {
            $res[] = 'B';

            return $p2;
        })
            ->then(null, function (string $v) use (&$res): void {
                $res[] = 'C:'.$v;
            });
        $p->reject('a');
        $p->then(null, function (string $v) use (&$res): void {
            $res[] = 'D:'.$v;
        });
        P\Utils::queue()->run();
        $this->assertSame(['A:foo', 'B', 'D:a', 'C:foo'], $res);
    }

    public function testDoesNotForwardRejectedPromise(): void
    {
        $res = [];
        $p = new Promise();
        $p2 = new Promise();
        $p2->cancel();
        $p2->then(function (string $v) use (&$res): string {
            $res[] = "B:$v";

            return $v;
        });
        $p->then(function (string $v) use ($p2, &$res): PromiseInterface {
            $res[] = "B:$v";

            return $p2;
        })
            ->then(function (string $v) use (&$res): void {
                $res[] = 'C:'.$v;
            });
        $p->resolve('a');
        $p->then(function (string $v) use (&$res): void {
            $res[] = 'D:'.$v;
        });
        P\Utils::queue()->run();
        $this->assertSame(['B:a', 'D:a'], $res);
    }

    public function testRecursivelyForwardsWhenOnlyThennable(): void
    {
        $res = [];
        $p = new Promise();
        $p2 = new Thennable();
        $p2->resolve('foo');
        $p2->then(function (string $v) use (&$res): void {
            $res[] = 'A:'.$v;
        });
        $p->then(function () use ($p2, &$res): Thennable {
            $res[] = 'B';

            return $p2;
        })
            ->then(function (string $v) use (&$res): void {
                $res[] = 'C:'.$v;
            });
        $p->resolve('a');
        $p->then(function (string $v) use (&$res): void {
            $res[] = 'D:'.$v;
        });
        P\Utils::queue()->run();
        $this->assertSame(['A:foo', 'B', 'D:a', 'C:foo'], $res);
    }

    public function testRecursivelyForwardsWhenNotInstanceOfPromise(): void
    {
        $res = [];
        $p = new Promise();
        $p2 = new NotPromiseInstance();
        $p2->then(function (string $v) use (&$res): void {
            $res[] = 'A:'.$v;
        });
        $p->then(function () use ($p2, &$res): PromiseInterface {
            $res[] = 'B';

            return $p2;
        })
            ->then(function (string $v) use (&$res): void {
                $res[] = 'C:'.$v;
            });
        $p->resolve('a');
        $p->then(function (string $v) use (&$res): void {
            $res[] = 'D:'.$v;
        });
        P\Utils::queue()->run();
        $this->assertSame(['B', 'D:a'], $res);
        $p2->resolve('foo');
        P\Utils::queue()->run();
        $this->assertSame(['B', 'D:a', 'A:foo', 'C:foo'], $res);
    }

    public function testForwardsHandlersThroughPromisesResolvedWithPromises(): void
    {
        $res = [];
        $p = new Promise();
        $p2 = new Promise();
        $p3 = new Promise();
        $p->then(function (string $v) use (&$res): void {
            $res[] = 'A:'.$v;
        });
        $p2->then(function (string $v) use (&$res): void {
            $res[] = 'B:'.$v;
        });
        $p3->then(function (string $v) use (&$res): void {
            $res[] = 'C:'.$v;
        });
        $p->resolve($p2);
        $p2->then(function (string $v) use (&$res): void {
            $res[] = 'D:'.$v;
        });
        $p2->resolve($p3);
        $p3->then(function (string $v) use (&$res): void {
            $res[] = 'E:'.$v;
        });
        $p3->resolve('foo');
        P\Utils::queue()->run();
        $this->assertSame(['C:foo', 'B:foo', 'A:foo', 'D:foo', 'E:foo'], $res);
    }

    public function testForwardsHandlersInOrderWhicheverListIsLonger(): void
    {
        $res = [];
        $add = function (Promise $p, string ...$names) use (&$res): void {
            foreach ($names as $name) {
                $p->then(function () use (&$res, $name): void {
                    $res[] = $name;
                });
            }
        };
        $p = new Promise();
        $p2 = new Promise();
        $p3 = new Promise();
        $p4 = new Promise();
        $p5 = new Promise();
        $p6 = new Promise();
        $p7 = new Promise();
        $add($p, 'A1', 'A2', 'A3');
        $add($p2, 'B1', 'B2');
        $p->resolve($p2);
        $add($p3, 'C1', 'C2', 'C3', 'C4', 'C5', 'C6');
        $p3->resolve($p2);
        $p2->resolve($p4);
        $add($p5, 'D1', 'D2', 'D3');
        $add($p6, 'E1', 'E2');
        $p5->resolve($p6);
        $p6->resolve($p4);
        $add($p4, 'F1');
        $add($p7, 'G1');
        $p4->resolve($p7);
        $p7->resolve('foo');
        P\Utils::queue()->run();
        $this->assertSame(
            ['G1', 'B1', 'B2', 'A1', 'A2', 'A3', 'C1', 'C2', 'C3', 'C4', 'C5', 'C6', 'E1', 'E2', 'D1', 'D2', 'D3', 'F1'],
            $res
        );
    }

    public function testForwardsHandlersThroughPromiseResolvedWithThennable(): void
    {
        $res = [];
        $p = new Promise();
        $p2 = new Promise();
        $p3 = new Thennable();
        $p->then(function (string $v) use (&$res): void {
            $res[] = 'A:'.$v;
        });
        $p->then(function (string $v) use (&$res): void {
            $res[] = 'B:'.$v;
        });
        $p2->then(function (string $v) use (&$res): void {
            $res[] = 'C:'.$v;
        });
        $p->resolve($p2);
        $p2->resolve($p3);
        $p3->resolve('foo');
        P\Utils::queue()->run();
        $this->assertSame(['C:foo', 'A:foo', 'B:foo'], $res);
    }

    public function testRejectsHandlersForwardedThroughPromiseWhenThenableThrows(): void
    {
        $thenable = new class {
            public function then(?callable $onFulfilled = null, ?callable $onRejected = null): void
            {
                throw new \RuntimeException('foo');
            }
        };

        $p = new Promise();
        $p2 = new Promise();
        $p->then(null, function (\Throwable $e) use (&$reason): void {
            $reason = $e;
        });
        $p->resolve($p2);
        $p2->resolve($thenable);
        P\Utils::queue()->run();

        $this->assertInstanceOf(\RuntimeException::class, $reason);
        $this->assertSame('foo', $reason->getMessage());
    }

    public function testRejectsHandlersWhenForwardedThenableThrows(): void
    {
        $thenable = new class {
            public function then(?callable $onFulfilled = null, ?callable $onRejected = null): void
            {
                throw new \RuntimeException('foo');
            }
        };

        $p = new Promise();
        $p->then(function () use ($thenable): object {
            return $thenable;
        })
            ->then(null, function (\Throwable $e) use (&$reason): void {
                $reason = $e;
            });
        $p->resolve('a');
        P\Utils::queue()->run();

        $this->assertInstanceOf(\RuntimeException::class, $reason);
        $this->assertSame('foo', $reason->getMessage());
    }

    public function testRejectsHandlersWhenForwardedThenableThrowsAfterKeepingCallbacks(): void
    {
        $thenable = new class {
            public function then(?callable $onFulfilled = null, ?callable $onRejected = null): void
            {
                P\Utils::queue()->add(function () use ($onFulfilled, $onRejected): void {
                    $onFulfilled('bar');
                    $onRejected('baz');
                });

                throw new \RuntimeException('foo');
            }
        };

        $res = [];
        $p = new Promise();
        $p->then(
            function (string $v) use (&$res): void {
                $res[] = $v;
            },
            function (\Throwable $e) use (&$res): void {
                $res[] = $e;
            }
        );
        $p->resolve($thenable);
        $this->assertSame([], $res);
        P\Utils::queue()->run();

        $this->assertCount(1, $res);
        $this->assertInstanceOf(\RuntimeException::class, $res[0]);
        $this->assertSame('foo', $res[0]->getMessage());
    }

    public function testIgnoresExceptionThrownByForwardedThenableAfterItSettles(): void
    {
        $thenable = new class {
            public function then(?callable $onFulfilled = null, ?callable $onRejected = null): void
            {
                $onFulfilled('foo');

                throw new \RuntimeException('bar');
            }
        };

        $p = new Promise();
        $p->then(function () use ($thenable): object {
            return $thenable;
        })
            ->then(function (string $v) use (&$value): void {
                $value = $v;
            });
        $p->resolve('a');
        P\Utils::queue()->run();

        $this->assertSame('foo', $value);
    }

    public function testCannotResolveWithSelf(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cannot fulfill or reject a promise with itself');

        $p = new Promise();
        $p->resolve($p);
    }

    public function testCannotRejectWithSelf(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cannot fulfill or reject a promise with itself');

        $p = new Promise();
        $p->reject($p);
    }

    public function testDoesNotBlowStackWhenWaitingOnNestedThens(): void
    {
        $inner = new Promise(function () use (&$inner): void {
            $inner->resolve(0);
        });
        $prev = $inner;
        for ($i = 1; $i < 100; ++$i) {
            $prev = $prev->then(function (int $i): int {
                return $i + 1;
            });
        }

        $parent = new Promise(function () use (&$parent, $prev): void {
            $parent->resolve($prev);
        });

        $this->assertSame(99, $parent->wait());
    }

    public function testOtherwiseIsSugarForRejections(): void
    {
        $p = new Promise();
        $p->reject('foo');
        $p->otherwise(function (string $v) use (&$c): void {
            $c = $v;
        });
        P\Utils::queue()->run();
        $this->assertSame($c, 'foo');
    }

    public function testRepeatedWaitFulfilled(): void
    {
        $promise = new Promise(function () use (&$promise): void {
            $promise->resolve('foo');
        });

        $this->assertSame('foo', $promise->wait());
        $this->assertSame('foo', $promise->wait());
    }

    public function testRepeatedWaitRejected(): void
    {
        $promise = new Promise(function () use (&$promise): void {
            $promise->reject(new \RuntimeException('foo'));
        });

        $exceptionCount = 0;
        try {
            $promise->wait();
        } catch (\Exception $e) {
            $this->assertSame('foo', $e->getMessage());
            ++$exceptionCount;
        }

        try {
            $promise->wait();
        } catch (\Exception $e) {
            $this->assertSame('foo', $e->getMessage());
            ++$exceptionCount;
        }

        $this->assertSame(2, $exceptionCount);
    }
}
