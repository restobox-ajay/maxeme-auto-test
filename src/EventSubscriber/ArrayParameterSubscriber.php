<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * #826 (global fix): `start[]=x` where a controller reads a scalar makes Symfony throw
 * BadRequestException ("Input value contains a non-scalar value"), which the error page renders as an
 * HTML 400. The scripts behind the admin's JSON endpoints read `message` off the answer, so a
 * JSON-expecting caller gets the same {success:false, message} 422 as any other refused input.
 * A browser request (Accept: text/html) keeps Symfony's own 400 page.
 */
final class ArrayParameterSubscriber implements EventSubscriberInterface
{
    use RefusedRequestResponseTrait;

    public const MESSAGE = 'A field was sent as a list where a single value is expected. Nothing was changed.';

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['onKernelException', 0],
        ];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->getThrowable() instanceof BadRequestException || !$this->expectsJson($event->getRequest())) {
            return;
        }

        $event->setResponse(new JsonResponse([
            'success' => false,
            'ok' => false,
            'message' => self::MESSAGE,
            'errors' => [self::MESSAGE],
        ], Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
