<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Controller;

use App\Controller\Admin\SystemController;
use App\Entity\AdminUser;
use App\Maxeme\Controller\ReportController;
use App\Maxeme\Security\StaffRole;
use App\Service\BusinessDate;
use App\Tests\DoctrineIntegrationTestCase;
use App\Tests\Maxeme\Support\CallsControllers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/** #822: numeric list parameters on the reports and the log viewers. */
final class ListFamilyParamsTest extends DoctrineIntegrationTestCase
{
    use CallsControllers;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = (new AdminUser())->setEmail('super@example.invalid')->setPassword('x')->setRoles([StaffRole::SuperAdmin->value, 'ROLE_SUPER_ADMIN']);
        $this->em->persist($admin);
        $this->em->flush();
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($admin, 'admin', $admin->getRoles()));
    }

    public function testAReportsNonNumericPageIsPageOne(): void
    {
        foreach (['abc', '', '1.5', '9999999999999999999999'] as $page) {
            $paged = ReportController::paged(range(1, 130), new Request(['page' => $page]));

            self::assertContains($paged['page'], [1, $paged['pages']], $page);
        }
        self::assertSame(1, ReportController::paged(range(1, 130), new Request(['page' => ['1']]))['page']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function hostileParams(): iterable
    {
        yield 'page max int' => [['page' => '9223372036854775807']];
        yield 'limit zero' => [['limit' => '0']];
        yield 'limit huge' => [['limit' => '99999999999']];
        yield 'limit negative' => [['limit' => '-5']];
        yield 'array q' => [['q' => ['x'], 'sort' => ['y']]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hostileParams')]
    public function testTheErrorLogViewerSurvivesHostileParameters(array $query): void
    {
        $this->requestWithSession('GET', '/admin/error-log', [], $query);
        $request = Request::create('/admin/error-log', 'GET', $query);
        $controller = self::getContainer()->get(SystemController::class);

        $response = $controller->errorLog(self::getContainer()->get(EntityManagerInterface::class), $request);

        self::assertSame(200, $response->getStatusCode());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hostileParams')]
    public function testTheEmailLogViewerSurvivesHostileParameters(array $query): void
    {
        $request = Request::create('/admin/email-log', 'GET', $query);
        $this->requestWithSession('GET', '/admin/email-log', [], $query);
        $controller = self::getContainer()->get(SystemController::class);

        $response = $controller->emailLog(self::getContainer()->get(EntityManagerInterface::class), $request, self::getContainer()->get(BusinessDate::class));

        self::assertSame(200, $response->getStatusCode());
    }
}
