<?php

declare(strict_types=1);

namespace GuzzleHttp\Promise\Tests;

use GuzzleHttp\Promise\CancellationException;
use GuzzleHttp\Promise\Coroutine;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Promise\Utils;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class CoroutineTest extends TestCase
{
    public function testReturnsCoroutine(): void
    {
        $fn = function (): \Generator { yield 'foo'; };
        $this->assertInstanceOf(Coroutine::class, Coroutine::of($fn));
    }

    /**
     * @dataProvider promiseInterfaceMethodProvider
     */
    public function testShouldProxyPromiseMethodsToResultPromise(string $method, array $args = []): void
    {
        $coroutine = new Coroutine(function (): \Generator { yield 0; });
        $mockPromise = $this->createMock(PromiseInterface::class);
        $mockPromise->expects($this->once())->method($method)->with(...$args);

        $resultPromiseProp = (new ReflectionClass(Coroutine::class))->getProperty('result');

        if (PHP_VERSION_ID < 80100) {
            $resultPromiseProp->setAccessible(true);
        }

        $resultPromiseProp->setValue($coroutine, $mockPromise);

        $coroutine->{$method}(...$args);
    }

    public static function promiseInterfaceMethodProvider(): array
    {
        return [
            ['then', [null, null]],
            ['otherwise', [function (): void {}]],
            ['wait', [true]],
            ['getState', []],
            ['resolve', [null]],
            ['reject', [null]],
        ];
    }

    public function testShouldProxyResolveWithoutValueToResultPromiseAsNull(): void
    {
        $coroutine = new Coroutine(function (): \Generator { yield 0; });
        $mockPromise = $this->createMock(PromiseInterface::class);
        $mockPromise->expects($this->once())->method('resolve')->with(null);

        $resultPromiseProp = (new ReflectionClass(Coroutine::class))->getProperty('result');

        if (PHP_VERSION_ID < 80100) {
            $resultPromiseProp->setAccessible(true);
        }

        $resultPromiseProp->setValue($coroutine, $mockPromise);

        $coroutine->resolve();
    }

    public function testRejectsWithTypeErrorWhenResolvedWithSelf(): void
    {
        $coroutine = new Coroutine(function (): \Generator { yield new Promise(); });
        $coroutine->resolve($coroutine);

        $this->assertSame(PromiseInterface::REJECTED, $coroutine->getState());

        try {
            $coroutine->wait();
            $this->fail();
        } catch (\TypeError $e) {
            $this->assertSame('Cannot fulfill or reject a promise with itself', $e->getMessage());
        }
    }

    public function testRejectsWithTypeErrorWhenRejectedWithSelf(): void
    {
        $coroutine = new Coroutine(function (): \Generator { yield new Promise(); });
        $coroutine->reject($coroutine);

        $this->assertSame(PromiseInterface::REJECTED, $coroutine->getState());

        try {
            $coroutine->wait();
            $this->fail();
        } catch (\TypeError $e) {
            $this->assertSame('Cannot fulfill or reject a promise with itself', $e->getMessage());
        }
    }

    public function testShouldCancelResultPromiseAndOutsideCurrentPromise(): void
    {
        $coroutine = new Coroutine(function (): \Generator { yield 0; });

        $mockPromises = [
            'result' => $this->createMock(PromiseInterface::class),
            'currentPromise' => $this->createMock(PromiseInterface::class),
        ];
        foreach ($mockPromises as $propName => $mockPromise) {
            $mockPromise->expects($this->once())
                ->method('cancel')
                ->with();

            $promiseProp = (new ReflectionClass(Coroutine::class))->getProperty($propName);

            if (PHP_VERSION_ID < 80100) {
                $promiseProp->setAccessible(true);
            }

            $promiseProp->setValue($coroutine, $mockPromise);
        }

        $coroutine->cancel();
    }

    public function testCancelsCurrentPromiseWhenChainedPromiseIsCancelled(): void
    {
        $called = false;
        $promise = new Promise(null, function () use (&$called): void {
            $called = true;
        });
        $coroutine = Coroutine::of(function () use ($promise): \Generator {
            yield $promise;
        });

        $coroutine->then(function (): void {})->cancel();

        $this->assertTrue($called);
        $this->assertSame(PromiseInterface::REJECTED, $promise->getState());
    }

    public function testCancelsCurrentPromiseOnce(): void
    {
        $promise = $this->createMock(PromiseInterface::class);
        $promise->method('then')->willReturnSelf();
        $promise->expects($this->once())->method('cancel');
        $coroutine = Coroutine::of(function () use ($promise): \Generator {
            yield $promise;
        });

        $coroutine->cancel();

        $this->assertSame(PromiseInterface::REJECTED, $coroutine->getState());

        $this->expectException(CancellationException::class);

        $coroutine->wait();
    }

    public function testCancelsPromiseYieldedDuringCancellation(): void
    {
        $promise = new Promise(null, function () use (&$promise): void {
            $promise->reject('cancelled');
            Utils::queue()->run();
        });
        $next = new Promise();
        $coroutine = Coroutine::of(function () use ($promise, $next): \Generator {
            try {
                yield $promise;
            } catch (\Exception $e) {
                yield $next;
            }
        });

        $coroutine->cancel();

        $this->assertSame(PromiseInterface::REJECTED, $next->getState());
        $this->assertSame(PromiseInterface::REJECTED, $coroutine->getState());
    }

    public function testCurrentPromiseIsResetToNullAfterFulfilledCoroutine(): void
    {
        $coroutine = new Coroutine(function (): \Generator {
            yield new FulfilledPromise('ok');
        });

        Utils::queue()->run();

        $this->assertNull(PropertyHelper::get($coroutine, 'currentPromise'));

        $coroutine->cancel();

        $this->assertSame(PromiseInterface::FULFILLED, $coroutine->getState());
    }

    public function testCurrentPromiseIsResetToNullAfterRejectedCoroutine(): void
    {
        $coroutine = new Coroutine(function (): \Generator {
            yield new RejectedPromise('no');
        });

        Utils::queue()->run();

        $this->assertNull(PropertyHelper::get($coroutine, 'currentPromise'));

        $coroutine->cancel();

        $this->assertSame(PromiseInterface::REJECTED, $coroutine->getState());
    }

    public function testWaitShouldResolveChainedCoroutines(): void
    {
        $promisor = function (): Coroutine {
            return Coroutine::of(function (): \Generator {
                yield $promise = new Promise(function () use (&$promise): void {
                    $promise->resolve(1);
                });
            });
        };

        $promise = $promisor()->then($promisor)->then($promisor);

        $this->assertSame(1, $promise->wait());
    }

    public function testWaitShouldHandleIntermediateErrors(): void
    {
        $promise = Coroutine::of(function (): \Generator {
            yield $promise = new Promise(function () use (&$promise): void {
                $promise->resolve(1);
            });
        })
        ->then(function (): Coroutine {
            return Coroutine::of(function (): \Generator {
                yield $promise = new Promise(function () use (&$promise): void {
                    $promise->reject(new \Exception());
                });
            });
        })
        ->otherwise(function (?\Exception $error = null): int {
            if (!$error) {
                self::fail('Error did not propagate.');
            }

            return 3;
        });

        $this->assertSame(3, $promise->wait());
    }
}
