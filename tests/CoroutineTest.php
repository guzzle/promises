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
        $coroutine = Coroutine::of(function (): \Generator {
            yield new Promise();
        });

        $coroutine->resolve($coroutine);

        $this->assertSame(PromiseInterface::REJECTED, $coroutine->getState());

        try {
            $coroutine->wait();
            $this->fail('Expected TypeError');
        } catch (\TypeError $e) {
            $this->assertSame('Cannot fulfill or reject a promise with itself', $e->getMessage());
        }
    }

    public function testRejectsWithTypeErrorWhenRejectedWithSelf(): void
    {
        $coroutine = Coroutine::of(function (): \Generator {
            yield new Promise();
        });

        $coroutine->reject($coroutine);

        $this->assertSame(PromiseInterface::REJECTED, $coroutine->getState());

        try {
            $coroutine->wait();
            $this->fail('Expected TypeError');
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

    public function testCancelForwardsToCurrentPromiseOnce(): void
    {
        $yielded = $this->createMock(PromiseInterface::class);
        $yielded->method('then')->willReturnSelf();
        $yielded->expects($this->once())->method('cancel');
        $coroutine = Coroutine::of(function () use ($yielded): \Generator {
            yield $yielded;
        });

        $coroutine->cancel();

        $this->assertSame(PromiseInterface::REJECTED, $coroutine->getState());
    }

    public function testCancelsPromiseYieldedWhileCancellingCurrentPromise(): void
    {
        $onRejected = null;
        $yielded = $this->createMock(PromiseInterface::class);
        $yielded->method('then')
            ->willReturnCallback(function (?callable $onFulfilled, ?callable $onRejectedCallback) use (&$onRejected, $yielded): PromiseInterface {
                $onRejected = $onRejectedCallback;

                return $yielded;
            });
        $yielded->expects($this->once())
            ->method('cancel')
            ->willReturnCallback(function () use (&$onRejected): void {
                $onRejected(new CancellationException('Promise has been cancelled'));
            });
        $called = false;
        $next = new Promise(null, function () use (&$called): void {
            $called = true;
        });
        $coroutine = Coroutine::of(function () use ($yielded, $next): \Generator {
            try {
                yield $yielded;
            } catch (CancellationException $e) {
                yield $next;
            }
        });

        $coroutine->cancel();

        $this->assertTrue($called);
        $this->assertSame(PromiseInterface::REJECTED, $next->getState());
        $this->assertSame(PromiseInterface::REJECTED, $coroutine->getState());
    }
}
