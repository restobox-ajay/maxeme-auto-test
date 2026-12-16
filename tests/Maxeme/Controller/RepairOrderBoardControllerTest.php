<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Controller;

use App\Entity\AdminUser;
use App\Maxeme\Controller\RepairOrderBoardController;
use App\Maxeme\Document\DocumentNumbers;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Repository\AppointmentRepository;
use App\Maxeme\Security\StaffRole;
use App\Maxeme\Service\RepairOrderInvoicing;
use App\Maxeme\Service\RepairOrderStatusChange;
use App\Maxeme\Enum\RepairOrderStatus;
use App\Service\AppSettings;
use App\Tests\DoctrineIntegrationTestCase;
use App\Tests\Maxeme\Support\CallsControllers;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/** #826: array parameters on the board are the JSON 422 its script expects, or ignored; never a 400 page. */
final class RepairOrderBoardControllerTest extends DoctrineIntegrationTestCase
{
    use CallsControllers;

    private RepairOrder $repairOrder;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = (new AdminUser())->setEmail('super@example.invalid')->setPassword('x')->setRoles([StaffRole::SuperAdmin->value]);
        $this->repairOrder = new RepairOrder(5, 7);
        array_map($this->em->persist(...), [$admin, $this->repairOrder]);
        $this->em->flush();
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($admin, 'admin', $admin->getRoles()));
    }

    public function testAnArrayStatusIsAJson422TheBoardScriptCanRead(): void
    {
        $request = Request::create('/admin/repair-order-board/1/status', 'POST', ['status' => ['authorized']]);
        $response = self::getContainer()->get(RepairOrderBoardController::class)->move($this->repairOrder, $request, self::getContainer()->get(RepairOrderStatusChange::class), self::getContainer()->get(DocumentNumbers::class), self::getContainer()->get(RepairOrderInvoicing::class));

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame('Choose a status.', json_decode((string) $response->getContent(), true)['message']);
        self::assertSame(RepairOrderStatus::EstimateBeingBuilt, $this->repairOrder->getStatus(), 'unchanged');
    }

    public function testArrayPeriodAndStageParametersOnThePageAndTheCsvAreIgnored(): void
    {
        $query = ['open' => ['1'], 'from' => ['2026-01-01'], 'to' => ['x'], 'stage' => ['authorized']];
        $controller = self::getContainer()->get(RepairOrderBoardController::class);

        $page = $controller->index($this->requestWithSession('GET', '/admin/repair-order-board', [], $query), self::getContainer()->get(AppointmentRepository::class));
        self::assertSame(200, $page->getStatusCode());

        $csv = $controller->export(Request::create('/admin/repair-order-board.csv', 'GET', $query), self::getContainer()->get(\App\Maxeme\Audit\ActivityRecorder::class), self::getContainer()->get(DocumentNumbers::class));
        self::assertSame(200, $csv->getStatusCode());
    }
}
