<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\EventSubscriber\ArrayParameterSubscriber;
use App\Maxeme\Controller\ScheduleController;
use App\Security\Csrf\Csrf;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/** #826: an array where a scalar is read is a JSON 422 for JSON callers, Symfony's page for browsers, and never a CSRF pass. */
final class ArrayParameterSubscriberTest extends KernelTestCase
{
    /** The exception the real endpoints raise: the same read their controllers do. */
    private function thrownBy(Request $request, string $field): BadRequestException
    {
        try {
            (string) $request->request->get($field);
        } catch (BadRequestException $exception) {
            return $exception;
        }
        self::fail('reading an array as a scalar should throw');
    }

    private function dispatch(Request $request, \Throwable $exception): ExceptionEvent
    {
        self::bootKernel();
        $event = new ExceptionEvent(self::$kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception);
        self::getContainer()->get('event_dispatcher')->dispatch($event, KernelEvents::EXCEPTION);

        return $event;
    }

    /** @return iterable<string, array{string, string}> */
    public static function endpoints(): iterable
    {
        yield 'appointment time, start[]' => ['/admin/appointments/1/time', 'start'];
        yield 'appointment time, end[]' => ['/admin/appointments/1/time', 'end'];
        yield 'board status, _token[]' => ['/admin/repair-order-board/1/status', '_token'];
    }

    #[DataProvider('endpoints')]
    public function testAJsonCallerGetsA422WithAMessage(string $uri, string $field): void
    {
        $request = Request::create($uri, 'POST', [$field => ['x']], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $event = $this->dispatch($request, $this->thrownBy($request, $field));

        $response = $event->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(422, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        self::assertFalse($body['success']);
        self::assertSame(ArrayParameterSubscriber::MESSAGE, $body['message']);
    }

    public function testAnAcceptJsonHeaderAloneIsEnough(): void
    {
        $request = Request::create('/admin/appointments/1/time', 'POST', ['start' => ['x']], [], [], ['HTTP_ACCEPT' => 'application/json']);

        self::assertSame(422, $this->dispatch($request, $this->thrownBy($request, 'start'))->getResponse()?->getStatusCode());
    }

    public function testABrowserRequestKeepsItsCurrentBehaviour(): void
    {
        $request = Request::create('/admin/appointments/1/time', 'POST', ['start' => ['x']], [], [], ['HTTP_ACCEPT' => 'text/html,application/xhtml+xml']);

        $response = $this->dispatch($request, $this->thrownBy($request, 'start'))->getResponse();
        self::assertNotInstanceOf(JsonResponse::class, $response, 'left to Symfony: its own 400 page');
        self::assertSame(400, $response?->getStatusCode());
    }

    public function testOtherExceptionsAreLeftAlone(): void
    {
        $request = Request::create('/admin/appointments/1/time', 'POST', [], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        $response = $this->dispatch($request, new \RuntimeException('boom'))->getResponse();
        self::assertNotInstanceOf(JsonResponse::class, $response);
        self::assertSame(500, $response?->getStatusCode());
    }

    public function testTheAppointmentTimeActionReallyRaisesIt(): void
    {
        self::bootKernel();
        $request = Request::create('/admin/appointments/1/time', 'POST', ['start' => ['x']]);

        $this->expectException(BadRequestException::class);
        $reflection = new \ReflectionMethod(ScheduleController::class, 'time');
        $reflection->invoke(self::getContainer()->get(ScheduleController::class), (new \ReflectionClass(\App\Maxeme\Entity\Appointment::class))->newInstanceWithoutConstructor(), $request);
    }

    /** `_token[]=x` is never a valid token: CSRF refuses it (the subscriber's 403) instead of throwing, whatever the caller expects. */
    #[DataProvider('tokens')]
    public function testAnArrayTokenNeverPassesCsrf(array $post, array $headers): void
    {
        self::bootKernel();
        $request = Request::create('/admin/repair-order-board/1/status', 'POST', $post, [], [], $headers);
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get(RequestStack::class)->push($request);
        $csrf = self::getContainer()->get(Csrf::class);
        if (isset($headers['HTTP_X_CSRF_TOKEN'])) {
            $request->headers->set('X-CSRF-Token', $csrf->token());
        }

        self::assertFalse($csrf->isValidRequest($request));
    }

    /** @return iterable<string, array{array, array}> */
    public static function tokens(): iterable
    {
        yield 'array only' => [['_token' => ['x']], []];
        yield 'empty array' => [['_token' => []], []];
        yield 'array beside a valid header' => [['_token' => ['x']], ['HTTP_X_CSRF_TOKEN' => 'placeholder']];
        yield 'nested array' => [['_token' => [['x']]], []];
    }
}
