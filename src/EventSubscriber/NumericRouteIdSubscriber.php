<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A record id in a URL (`{id}`, `{appointmentId}` ...) that cannot be a record id answers 404 instead of a 500 (#822).
 *
 * Routes with a `\d+` requirement still pass a number past PHP_INT_MAX, which a controller's `int $id`
 * argument turns into a TypeError before the lookup; routes with no requirement at all (error-log/{id})
 * passed any text there. Every id in this app is a positive whole number that fits an int, so one that does not
 * is simply "no such record", for every route at once.
 *
 * Runs after the router (priority 32) has put the route's parameters on the request.
 */
final class NumericRouteIdSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 31],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $params = $event->getRequest()->attributes->get('_route_params');
        if (!is_array($params)) {
            return;
        }

        foreach ($params as $name => $value) {
            if (!is_string($value) || (!in_array($name, ['id', 'entry'], true) && !str_ends_with((string) $name, 'Id'))) {
                continue;
            }
            if (!ctype_digit($value) || self::exceedsInt($value)) {
                throw new NotFoundHttpException('No such record.');
            }
        }
    }

    /** A digit string larger than PHP_INT_MAX (compared as text: it cannot be cast without overflowing). */
    private static function exceedsInt(string $digits): bool
    {
        $digits = ltrim($digits, '0');
        $max = (string) PHP_INT_MAX;

        return strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0);
    }
}
