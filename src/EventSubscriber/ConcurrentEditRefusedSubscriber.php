<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Maxeme\Concurrency\StaleVersionException;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A save that lost a race to another save of the same record is a 409 "reload and submit again",
 * never a blank 500. The version columns (#[ORM\Version] on RepairOrder, DeclinedWork, Reminder,
 * ServiceCategory, plus Estimate and SalesOrder) make Doctrine throw OptimisticLockException on ANY
 * flush that lands on a row someone committed meanwhile, including paths VersionGuard does not wrap
 * (a board move, a check-in). Catching locally stays an option for a nicer screen; forgetting to
 * still gives the right message. Shaped like StatusTransitionRefusedSubscriber.
 */
final class ConcurrentEditRefusedSubscriber implements EventSubscriberInterface
{
    use RefusedRequestResponseTrait;

    public const MESSAGE = 'This record was changed by someone else while you were working on it. Reload the page and submit again.';

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['onKernelException', 0]];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if (!$exception instanceof OptimisticLockException && !$exception instanceof StaleVersionException) {
            return;
        }
        $message = $exception instanceof StaleVersionException ? $exception->getMessage() : self::MESSAGE;
        $request = $event->getRequest();

        if ($this->expectsJson($request)) {
            $event->setResponse(new JsonResponse(['success' => false, 'ok' => false, 'message' => $message], Response::HTTP_CONFLICT));

            return;
        }

        try {
            $session = $request->getSession();
            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('error', $message);
            }
        } catch (SessionNotFoundException) {
        }
        $event->setResponse(new RedirectResponse($this->safeReturnUrl($request)));
    }
}
