<?php

declare(strict_types=1);

namespace App\Maxeme\Controller;

use App\Maxeme\Entity\Appointment;
use App\Maxeme\Enum\AppointmentStatus;
use App\Maxeme\Enum\AppointmentType;
use App\Maxeme\Enum\ClientProfileTab;
use App\Maxeme\Listing\ListQuery;
use App\Maxeme\Repository\AppointmentRepository;
use App\Maxeme\Schedule\CalendarView;
use App\Maxeme\Schedule\ScheduleCalendar;
use App\Maxeme\Schedule\ScheduleSettings;
use App\Maxeme\Security\Attribute\RequiresPermission;
use App\Maxeme\Security\Permission;
use App\Maxeme\Service\AppointmentService;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Schedule › Appointments: the shop calendar, its JSON feeds and the event actions (legacy
 * AppointmentController display / feed / time edit / status / delete / client info).
 */
#[Route('/admin/appointments', name: 'maxeme_appointment_')]
final class ScheduleController extends AbstractMaxemeController
{
    /** Flash type for the one-shot alert above the calendar (legacy session flags, e.g. "Invoice not found."). */
    public const ALERT = 'calendar_alert';

    public function __construct(
        private readonly ScheduleCalendar $calendar,
        private readonly AppointmentService $appointments,
    ) {
    }

    #[Route('', name: 'calendar', methods: ['GET'])]
    #[RequiresPermission(Permission::APPOINTMENT_VIEW)]
    public function index(Request $request, ScheduleSettings $settings, AppointmentRepository $appointments): Response
    {
        $view = CalendarView::fromRequest($request);
        $list = null;
        $day = null;
        if ($view === CalendarView::List) {
            // The list opens on today (mockup deba1ef); ?day=all lists every appointment.
            $day = (string) $request->query->get('day', $settings->toLocal(new \DateTimeImmutable())->format('Y-m-d'));
            $from = $day !== 'all' && \DateTimeImmutable::createFromFormat('!Y-m-d', $day) !== false ? $settings->dayStartsAt($day) : null;
            $day = $from !== null ? $day : 'all';
            $query = ListQuery::fromRequest($request, array_keys(AppointmentRepository::LIST_SORTS), $from !== null ? 'asc' : 'desc');
            $list = $appointments->findListPage(
                $query,
                $from,
                $from?->modify('+1 day'),
                isset($query->filters['start']) ? self::dateBoxRange($query->filters['start'], $settings) : null,
            );
        }

        return $this->render('maxeme/schedule/calendar.html.twig', [
            'view' => $view,
            'settings' => $settings,
            'list' => $list,
            'day' => $day,
            'statuses' => AppointmentStatus::cases(),
            'types' => AppointmentType::cases(),
        ]);
    }

    /**
     * The list's Date box (mockup): a day as shown ("11/20/2026", "11/20/26", "11/20" = this year)
     * or as stored ("2026-11-20"), as [from, to) in UTC; [x, x] (nothing) when it is not a date.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    private static function dateBoxRange(string $text, ScheduleSettings $settings): array
    {
        $day = null;
        if (preg_match('~^(\d{1,2})[/.-](\d{1,2})(?:[/.-](\d{2}|\d{4}))?$~', $text, $m) === 1) {
            $year = isset($m[3]) ? (strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3]) : (int) $settings->toLocal(new \DateTimeImmutable())->format('Y');
            $day = checkdate((int) $m[1], (int) $m[2], $year) ? sprintf('%04d-%02d-%02d', $year, $m[1], $m[2]) : null;
        } elseif (preg_match('~^(\d{4})-(\d{1,2})-(\d{1,2})$~', $text, $m) === 1) {
            $day = checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]) : null;
        }
        if ($day === null) {
            $never = new \DateTimeImmutable('@0');

            return [$never, $never];
        }
        $from = $settings->dayStartsAt($day);

        return [$from, $from->modify('+1 day')];
    }

    /** FullCalendar's event source: `start` and `end` (shop dates). */
    #[Route('/feed', name: 'feed', methods: ['GET'])]
    #[RequiresPermission(Permission::APPOINTMENT_VIEW)]
    public function feed(Request $request): JsonResponse
    {
        $start = self::date($request, 'start');
        $end = self::date($request, 'end');
        if (($tooWide = self::rangeRefusal($start, $end)) !== null) {
            return $this->json(['error' => $tooWide], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($this->calendar->events($start, $end));
    }

    /** Longest window the calendar feeds will answer (FullCalendar asks for a month or a list of a few weeks); #938. */
    private const MAX_FEED_DAYS = 100;

    /** Why a start to end window is refused (#938: 2000 to 2200 was a 500, 2020 to 2026 a 10 MB reply), or null when fine. */
    private static function rangeRefusal(string $start, string $end): ?string
    {
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $start);
        $to = \DateTimeImmutable::createFromFormat('!Y-m-d', $end);
        if ($from === false || $to === false || (int) $from->format('Y') < 2000 || (int) $to->format('Y') > 2100 || (int) $from->format('Y') > 2100 || (int) $to->format('Y') < 2000) {
            return 'Dates must be between 2000 and 2100.';
        }
        if ($to < $from) {
            return 'The end date is before the start date.';
        }
        if ($from->diff($to)->days > self::MAX_FEED_DAYS) {
            return sprintf('Ask for at most %d days at a time.', self::MAX_FEED_DAYS);
        }

        return null;
    }

    /** The booking form's day view: every slot with its count. */
    #[Route('/slots', name: 'slots', methods: ['GET'])]
    #[RequiresPermission(Permission::APPOINTMENT_EDIT)]
    public function slots(Request $request): JsonResponse
    {
        return $this->json($this->calendar->slotCounts(self::date($request, 'date')));
    }

    /** The booking form's month view: appointments per day. */
    #[Route('/days', name: 'days', methods: ['GET'])]
    #[RequiresPermission(Permission::APPOINTMENT_EDIT)]
    public function days(Request $request): JsonResponse
    {
        $start = self::date($request, 'start');
        $end = self::date($request, 'end');
        if (($tooWide = self::rangeRefusal($start, $end)) !== null) {
            return $this->json(['error' => $tooWide], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($this->calendar->dayCounts($start, $end));
    }

    /** Who starts in one slot (`at`, shop time). */
    #[Route('/slot', name: 'slot', methods: ['GET'])]
    #[RequiresPermission(Permission::APPOINTMENT_EDIT)]
    public function slot(Request $request): JsonResponse
    {
        return $this->json($this->calendar->slotAppointments((string) $request->query->get('at', '')));
    }

    /** Dragged or resized: `start` and `end`, shop time. */
    #[Route('/{id}/time', name: 'time', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::APPOINTMENT_EDIT)]
    public function time(#[MapEntity] Appointment $appointment, Request $request): JsonResponse
    {
        return $this->act(fn () => $this->appointments->move($appointment, (string) $request->request->get('start'), (string) $request->request->get('end')), $appointment, 'Appointment time saved.');
    }

    #[Route('/{id}/check-in', name: 'check_in', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::APPOINTMENT_EDIT)]
    public function checkIn(#[MapEntity] Appointment $appointment): JsonResponse
    {
        return $this->act(fn () => $this->appointments->checkIn($appointment), $appointment, 'Checked in.');
    }

    /** QA #47: No Show / Cancelled (a New one) or Extended (In Progress) from the lists' buttons; QA 672: a No Show back to New. */
    #[Route('/{id}/status/{status}', name: 'status', requirements: ['id' => '\d+', 'status' => 'no_show|cancelled|extended|new'], methods: ['POST'])]
    #[RequiresPermission(Permission::APPOINTMENT_EDIT)]
    public function status(#[MapEntity] Appointment $appointment, string $status): JsonResponse
    {
        $to = AppointmentStatus::from($status);

        return $this->act(fn () => $this->appointments->markStatus($appointment, $to), $appointment, $to === AppointmentStatus::New ? 'No Show undone: the appointment is booked again and can be checked in.' : sprintf('Marked %s.', $to->label()));
    }

    #[Route('/{id}/delete', name: 'delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::APPOINTMENT_EDIT)]
    public function delete(#[MapEntity] Appointment $appointment): JsonResponse
    {
        try {
            $withRepairOrder = $this->appointments->delete($appointment);
        } catch (\DomainException $exception) {
            return $this->json(['message' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->json(['message' => $withRepairOrder ? 'Appointment deleted, with its empty repair order.' : 'Appointment deleted.']);
    }

    /** The event strip's client icon: the client's profile, on its Appointments tab. */
    #[Route('/{id}/client', name: 'client', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[RequiresPermission(Permission::APPOINTMENT_VIEW)]
    public function client(#[MapEntity] Appointment $appointment): RedirectResponse
    {
        return $this->redirectToRoute('maxeme_client_show', ['id' => $appointment->getClient()->getId(), 'tab' => ClientProfileTab::Appointments->value]);
    }

    /** Runs $change, answering the appointment's updated calendar event, or the refusal. */
    private function act(callable $change, Appointment $appointment, string $message): JsonResponse
    {
        try {
            $change();
        } catch (\DomainException $exception) {
            return $this->json(['message' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(['message' => $message, 'event' => $this->calendar->event($appointment)]);
    }

    /** A Y-m-d query parameter (FullCalendar also sends times and offsets: only the date is used). */
    private static function date(Request $request, string $name): string
    {
        $date = substr((string) $request->query->get($name, ''), 0, 10);

        return \DateTimeImmutable::createFromFormat('!Y-m-d', $date) !== false ? $date : (new \DateTimeImmutable())->format('Y-m-d');
    }
}
