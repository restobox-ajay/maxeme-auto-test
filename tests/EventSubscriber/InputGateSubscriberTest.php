<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\EventSubscriber\InputGateSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

final class InputGateSubscriberTest extends TestCase
{
    private function gate(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, $type);
        (new InputGateSubscriber())->onKernelRequest($event);

        return $event;
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $post */
    private function request(array $query = [], array $post = []): Request
    {
        $request = Request::create('/admin/anything?' . http_build_query($query), $post === [] ? 'GET' : 'POST', $post);
        $request->headers->set('Accept', 'application/json');

        return $request;
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function refused(): iterable
    {
        yield 'literal year 10000 start' => [[], ['start' => '10000-01-01 05:00:00']];
        yield 'the live bug: 9999-12-31 start is beyond the tight range' => [[], ['start' => '9999-12-31 23:00:00']];
        yield 'nested appointment row start' => [[], ['appointments' => [['start' => '9999-12-31T23:00', 'duration' => '2']]]];
        yield 'pre-2000 scheduling start' => [[], ['start' => '1999-12-31 10:00:00']];
        yield 'promised beyond tight' => [[], ['appointments' => [['start' => '2026-12-20T10:00', 'promised' => '9999-01-01T00:00']]]];
        yield 'year 10000 on an unknown param (loose still bounds it)' => [['date_from' => '10000-01-01'], []];
        yield 'before 1900 on an unknown param' => [['invoice_date' => '1899-12-31'], []];
        yield 'year 10000 in a query start is still refused (loose)' => [['start' => '10000-01-01'], []];
        yield 'appointment duration over a day' => [[], ['appointments' => [['start' => '2026-12-20T10:00', 'duration' => '25']]]];
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $post */
    #[DataProvider('refused')]
    public function testRefuses(array $query, array $post): void
    {
        $event = $this->gate($this->request($query, $post));

        self::assertTrue($event->hasResponse());
        self::assertSame(422, $event->getResponse()->getStatusCode());
        self::assertInstanceOf(JsonResponse::class, $event->getResponse());
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function passed(): iterable
    {
        yield 'a 2019 report filter (loose)' => [['date_from' => '2019-01-01', 'date_to' => '2019-12-31'], []];
        yield 'a backdated invoice date (loose)' => [[], ['invoice_date' => '2015-03-04']];
        yield 'a 1970 date on an unknown param (loose)' => [[], ['born' => '1970-05-05']];
        yield 'a normal appointment' => [[], ['appointments' => [['start' => '2026-12-23T10:00', 'duration' => '1']]]];
        yield 'a duration elsewhere is not an appointment length' => [[], ['duration' => '99999', 'cart' => ['duration' => '31536000']]];
        yield 'text that is not date shaped' => [[], ['start' => 'whenever', 'note' => '10000-01-01 is a long way off']];
        yield 'nothing posted' => [[], []];
        yield 'a list filter reading pre-2000 history (query is loose)' => [['filters' => ['start' => '1998-06-01']], []];
        yield 'the calendar feed browsing past today + 7 years (query is loose)' => [['start' => '2040-01-01', 'end' => '2040-02-01'], []];
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $post */
    #[DataProvider('passed')]
    public function testPasses(array $query, array $post): void
    {
        self::assertFalse($this->gate($this->request($query, $post))->hasResponse());
    }

    public function testIgnoresSubRequests(): void
    {
        self::assertFalse($this->gate($this->request([], ['start' => '10000-01-01']), HttpKernelInterface::SUB_REQUEST)->hasResponse());
    }

    public function testABrowserGetsA422PageNotAFlashRedirect(): void
    {
        $request = Request::create('/admin/x', 'POST', ['start' => '10000-01-01 00:00:00']);
        $request->headers->set('Accept', 'text/html');

        $response = $this->gate($request)->getResponse();
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('out of range', (string) $response->getContent());
    }

    public function testRunsOnKernelRequestBeforeTheFirewallAndController(): void
    {
        $events = InputGateSubscriber::getSubscribedEvents();
        self::assertArrayHasKey(KernelEvents::REQUEST, $events);
        self::assertGreaterThan(8, $events[KernelEvents::REQUEST][1], 'must run before the firewall (priority 8)');
    }
}
