<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * MA-014: staff land on the appointment calendar after login. `default_target_path` alone is not enough:
 * the login returns to the page asked for before it, and opening the bare admin URL (`/admin`, the
 * Dashboard) is the usual way to reach the login, so the Dashboard kept winning. A deep link (a repair
 * order, a client) still comes back to that page; only the bare `/admin` is sent to the calendar.
 */
final class AdminLoginLandingSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly UrlGeneratorInterface $urls)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // The form login's redirect is already on the event; run before RememberMeListener (-64) so its cookie lands on our redirect.
        return [LoginSuccessEvent::class => ['onLoginSuccess', -16]];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        if ($event->getFirewallName() !== 'admin') {
            return;
        }
        $response = $event->getResponse();
        if (!$response instanceof RedirectResponse) {
            return;
        }
        $path = rtrim((string) parse_url($response->getTargetUrl(), PHP_URL_PATH), '/');
        if ($path === '/admin' || $path === '') {
            $event->setResponse(new RedirectResponse($this->urls->generate('maxeme_appointment_calendar')));
        }
    }
}
