<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\EventSubscriber\NumericRouteIdSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** #822: an id that cannot be a record id is a 404 on every route, not a TypeError 500. */
final class NumericRouteIdSubscriberTest extends TestCase
{
    private function dispatch(array $routeParams): void
    {
        $request = new Request();
        $request->attributes->set('_route_params', $routeParams);
        (new NumericRouteIdSubscriber())->onKernelRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
    }

    #[DataProvider('badIds')]
    public function testRefusesIdsThatCannotBeRecordIds(array $params): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->dispatch($params);
    }

    public static function badIds(): iterable
    {
        yield 'past PHP_INT_MAX' => [['id' => '9223372036854775808']];
        yield 'a much longer number' => [['id' => str_repeat('9', 40)]];
        yield 'not a number (error-log/{id} has no requirement)' => [['id' => 'abc']];
        yield 'the Activity Log entry param' => [['entry' => '9223372036854775808']];
        yield 'a second id param' => [['id' => '5', 'appointmentId' => '99999999999999999999']];
    }

    public function testAcceptsOrdinaryIdsAndIgnoresOtherParameters(): void
    {
        $this->dispatch(['id' => '9223372036854775807', 'appointmentId' => '0012', 'invoiceKey' => 'zz-not-an-id', 'kind' => 'queue']);
        $this->addToAssertionCount(1);
    }
}
