<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Validation\DateBounds;
use App\Validation\MaxInterval;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The front gate (the #796/#818/#832 cluster): refuses a request whose date parameters no database
 * can hold, BEFORE any controller, DTO or writer has done anything with them. By the time a DTO sees
 * a date it is too late for the endpoints that have no DTO, and a derived date (start + duration) can
 * leave the range even when every posted value looked fine.
 *
 * Policy, not a blanket clamp. Every date-shaped value in the query string and the posted body is
 * found (nested arrays included, e.g. appointments[0][start]) and judged by the NAME of its field:
 *  - a name in SCHEDULING_FIELDS gets DateBounds::tight() (2000 .. today + 7 years);
 *  - every other date-shaped value gets DateBounds::loose() (1900 .. 9999), so a report filter or a
 *    backdated invoice or payment date is never false-rejected.
 * A posted appointment length ("appointments[n][duration]", hours) is held to MaxInterval::appointment().
 * Other "duration" fields (cart hold seconds, warranty or payment terms) are NOT touched.
 *
 * The response is the 422 the validation path answers with (JSON for an XHR or API caller, a plain
 * page otherwise), so a caller sees one shape for "the input was bad".
 */
final class InputGateSubscriber implements EventSubscriberInterface
{
    use RefusedRequestResponseTrait;

    /** Scheduling fields (an appointment's start, end and promised time, a reminder's day: reminders look months ahead, never to 1969 or 9999): the tight range applies. */
    public const SCHEDULING_FIELDS = ['start', 'end', 'promised', 'start_time', 'end_time', 'promised_at', 'reminder_date'];

    /** @param list<string> $schedulingFields field names (the last key of the posted name) held to the tight range */
    public function __construct(
        private readonly array $schedulingFields = self::SCHEDULING_FIELDS,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // After the router (32), before the firewall (8) and the controller: nothing has run yet.
        return [KernelEvents::REQUEST => ['onKernelRequest', 16]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $messages = [];
        // A query string only reads (a list filter, the calendar feed, a report range): it can look at
        // any storable date, so it is held to the loose range only. The tight scheduling range is for
        // what is being WRITTEN, the posted body.
        $this->scan($request->query->all(), [], $messages, false);
        $this->scan($request->request->all(), [], $messages, true);
        if ($messages === []) {
            return;
        }

        $event->setResponse($this->response($request, array_values(array_unique($messages))));
    }

    /**
     * @param array<array-key, mixed> $values
     * @param list<string>            $path   the field names above these values
     * @param list<string>            $messages
     * @param bool                    $writes   the posted body (scheduling fields get the tight range) or the query string (loose only)
     */
    private function scan(array $values, array $path, array &$messages, bool $writes): void
    {
        foreach ($values as $name => $value) {
            $here = [...$path, (string) $name];
            if (is_array($value)) {
                $this->scan($value, $here, $messages, $writes);
                continue;
            }
            if (!is_string($value)) {
                continue;
            }

            if ($this->isAppointmentDuration($here)) {
                if (trim($value) !== '' && preg_match('/^\d+(\.\d+)?$/', trim($value)) === 1 && !MaxInterval::appointment()->allowsHours($value)) {
                    $messages[] = sprintf('The %s must be between 0.5 and 24 hours.', $here[array_key_last($here)]);
                }
                continue;
            }

            if (!DateBounds::looksLikeDate($value)) {
                continue;
            }
            if (!DateBounds::isRealDate($value)) {
                $messages[] = sprintf('The %s "%s" is not a real date or time.', $here[array_key_last($here)], mb_substr($value, 0, 40));
                continue;
            }
            $bounds = $writes && in_array(strtolower($here[array_key_last($here)]), $this->schedulingFields, true) ? DateBounds::tight() : DateBounds::loose();
            if (!$bounds->containsString($value)) {
                $messages[] = sprintf('The %s "%s" is out of range. %s', $here[array_key_last($here)], mb_substr($value, 0, 40), $bounds->message());
            }
        }
    }

    /** @param list<string> $path */
    private function isAppointmentDuration(array $path): bool
    {
        return strtolower($path[array_key_last($path)]) === 'duration' && in_array('appointments', $path, true);
    }

    /** @param list<string> $messages */
    private function response(Request $request, array $messages): Response
    {
        $message = implode(' ', $messages);

        if ($this->expectsJson($request)) {
            return new JsonResponse([
                'success' => false,
                'ok' => false,
                'message' => $message,
                'errors' => $messages,
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new Response(
            '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Date out of range</title></head><body><p>'
            . htmlspecialchars($message, ENT_QUOTES) . '</p></body></html>',
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
