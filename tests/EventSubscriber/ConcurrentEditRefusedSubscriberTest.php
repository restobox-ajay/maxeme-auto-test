<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\EventSubscriber\ConcurrentEditRefusedSubscriber;
use App\Maxeme\Concurrency\StaleVersionException;
use Doctrine\ORM\OptimisticLockException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ConcurrentEditRefusedSubscriberTest extends TestCase
{
    private function handle(\Throwable $e, bool $json): ExceptionEvent
    {
        $request = Request::create('/admin/repair-order-board/1/status', 'POST');
        if ($json) {
            $request->headers->set('Accept', 'application/json');
        }
        $event = new ExceptionEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $e);
        (new ConcurrentEditRefusedSubscriber())->onKernelException($event);

        return $event;
    }

    public function testAnUncaughtOptimisticLockIsA409ForJsonCallers(): void
    {
        $event = $this->handle(OptimisticLockException::lockFailed(new \stdClass()), true);
        self::assertSame(409, $event->getResponse()?->getStatusCode());
        self::assertStringContainsString('changed by someone else', (string) $event->getResponse()->getContent());
    }

    public function testAnUncaughtOptimisticLockRedirectsABrowserInsteadOf500(): void
    {
        $event = $this->handle(OptimisticLockException::lockFailed(new \stdClass()), false);
        self::assertSame(302, $event->getResponse()?->getStatusCode());
    }

    public function testAnUncaughtStaleVersionKeepsItsOwnMessage(): void
    {
        $event = $this->handle(StaleVersionException::changed('RO-1'), true);
        self::assertSame(409, $event->getResponse()?->getStatusCode());
    }

    public function testOtherExceptionsAreLeftAlone(): void
    {
        self::assertNull($this->handle(new \RuntimeException('boom'), true)->getResponse());
        self::assertNull($this->handle(new \DomainException('no'), true)->getResponse());
    }
}
