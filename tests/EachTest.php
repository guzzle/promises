<?php

declare(strict_types=1);

namespace GuzzleHttp\Promise\Tests;

use GuzzleHttp\Promise as P;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\RejectedPromise;
use PHPUnit\Framework\TestCase;

class EachTest extends TestCase
{
    public function testCallsEachLimit(): void
    {
        $p = new Promise();
        $aggregate = P\Each::ofLimit([$p], 2);

        $p->resolve('a');
        P\Utils::queue()->run();
        $this->assertTrue(P\State::isFulfilled($aggregate));
    }

    public function testEachLimitAllRejectsOnFailure(): void
    {
        $p = [new FulfilledPromise('a'), new RejectedPromise('b')];
        $aggregate = P\Each::ofLimitAll($p, 2);

        P\Utils::queue()->run();
        $this->assertTrue(P\State::isRejected($aggregate));

        $result = P\Utils::inspect($aggregate);
        $this->assertSame('b', $result['reason']);
    }

    public function testEachLimitAllWaitThrowsTheFirstFailure(): void
    {
        $a = new Promise();
        $b = new Promise();
        $aggregate = P\Each::ofLimitAll([$a, $b], 2);
        $b->reject(new \UnexpectedValueException('b'));
        $a->reject(new \RuntimeException('a'));

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('b');
        $aggregate->wait();
    }
}
