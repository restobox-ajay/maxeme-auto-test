<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Service\UploadLimit;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * QA 874: a body above post_max_size reaches PHP as an empty form (no fields, no files, so no CSRF
 * token either), which used to surface as a CSRF failure or a 500. Say what happened instead, through
 * the same validation response (flash and redirect, or JSON 422) every other refusal uses.
 */
final class UploadTooLargeSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onKernelRequest', 8]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !in_array($request->getMethod(), ['POST', 'PUT', 'PATCH'], true)) {
            return;
        }
        $length = (int) $request->server->get('CONTENT_LENGTH', 0);
        if (!UploadLimit::requestExceedsPostMax($length) || $request->request->count() > 0 || $request->files->count() > 0) {
            return;
        }

        $message = sprintf('That upload is too big (%s). The largest you can upload is %s.', UploadLimit::label($length), UploadLimit::maxLabel());

        throw new ValidationFailedException(null, new ConstraintViolationList([new ConstraintViolation($message, null, [], null, 'upload', null)]));
    }
}
