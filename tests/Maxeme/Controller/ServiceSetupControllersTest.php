<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Controller;

use App\Entity\AdminUser;
use App\Maxeme\Controller\ServiceCategoryController;
use App\Maxeme\Controller\ServiceReminderController;
use App\Maxeme\Controller\ServiceReminderTemplateController;
use App\Maxeme\Entity\ServiceCategory;
use App\Maxeme\Entity\ServiceItem;
use App\Maxeme\Entity\ServiceReminder;
use App\Maxeme\Entity\ServiceReminderTemplate;
use App\Maxeme\Security\StaffRole;
use App\Tests\DoctrineIntegrationTestCase;
use App\Tests\Maxeme\Support\CallsControllers;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/** #894 (category names), #896 (service reminders and templates). */
final class ServiceSetupControllersTest extends DoctrineIntegrationTestCase
{
    use CallsControllers;

    private ServiceItem $service;
    private ServiceReminderTemplate $template;
    private ServiceReminder $reminder;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = (new AdminUser())->setEmail('super@example.invalid')->setPassword('x')->setRoles([StaffRole::SuperAdmin->value]);
        $this->service = (new ServiceItem())->setName('Oil change')->setPrice('50.00');
        $this->template = (new ServiceReminderTemplate())->setName('Basic')->setSubject('Time for service')->setBody('<p>Hi</p>');
        $this->reminder = (new ServiceReminder($this->service))->setReminderDays(90)->setTemplate($this->template);
        array_map($this->em->persist(...), [$admin, $this->service, $this->template, $this->reminder, (new ServiceCategory())->setName('Brakes')]);
        $this->em->flush();
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($admin, 'admin', $admin->getRoles()));
    }

    public function testAnArrayTemplateIdIsRefusedAndTheStoredTemplateKept(): void
    {
        $request = $this->requestWithSession('POST', '/admin/service-reminders/1', ['service_id' => (string) $this->service->getId(), 'reminder_days' => '60', 'template_id' => ['x']]);
        self::getContainer()->get(ServiceReminderController::class)->update($this->reminder, $request);

        self::assertNotSame([], $this->flashes($request, 'error'));
        $this->em->clear();
        $stored = $this->em->getRepository(ServiceReminder::class)->find($this->reminder->getId());
        self::assertSame($this->template->getId(), $stored->getTemplateId(), 'the stored template is not wiped');
        self::assertSame(90, $stored->getReminderDays(), 'nothing else changed either');
    }

    public function testAnArrayMessageIsRefusedAndTheStoredMessageKept(): void
    {
        $this->reminder->setMessage('Keep me');
        $this->em->flush();
        $request = $this->requestWithSession('POST', '/admin/service-reminders/1', ['service_id' => (string) $this->service->getId(), 'reminder_days' => '60', 'template_id' => (string) $this->template->getId(), 'message' => ['x']]);
        self::getContainer()->get(ServiceReminderController::class)->update($this->reminder, $request);

        $this->em->clear();
        self::assertSame('Keep me', $this->em->getRepository(ServiceReminder::class)->find($this->reminder->getId())->getMessage());
    }

    public function testCrLfInATemplateSubjectBecomesOneLine(): void
    {
        $request = $this->requestWithSession('POST', '/admin/service-reminder-templates/new', ['name' => 'Injected', 'subject' => "Hello\r\nBcc: attacker@example.com", 'body' => '<p>x</p>']);
        self::getContainer()->get(ServiceReminderTemplateController::class)->new($request);

        $this->em->clear();
        $stored = $this->em->getRepository(ServiceReminderTemplate::class)->findOneBy(['name' => 'Injected']);
        self::assertNotNull($stored);
        self::assertStringNotContainsString("\n", $stored->getSubject());
        self::assertStringNotContainsString("\r", $stored->getSubject());
    }

    public function testAZeroWidthOrNewlineVariantOfACategoryNameIsADuplicate(): void
    {
        // A control case: a genuinely new name through the same request shape IS created (so the refusals below are the duplicate rule's).
        $this->em->clear();
        $request = $this->requestWithSession('POST', '/admin/service-categories/new', ['name' => 'Tires', 'status' => 'Visible']);
        self::getContainer()->get(ServiceCategoryController::class)->new($request);
        self::assertSame(1, $this->em->getRepository(ServiceCategory::class)->count(['name' => 'Tires']), 'the request shape is valid');

        foreach (["Brakes\u{200B}", "Bra\u{200B}kes", "Brakes\n", "brakes"] as $variant) {
            $request = $this->requestWithSession('POST', '/admin/service-categories/new', ['name' => $variant, 'status' => 'Visible']);
            self::getContainer()->get(ServiceCategoryController::class)->new($request);
        }

        $this->em->clear();
        self::assertSame(1, $this->em->getRepository(ServiceCategory::class)->count(['name' => 'Brakes']));
        self::assertSame(2, $this->em->getRepository(ServiceCategory::class)->count([]), json_encode(array_map(static fn ($c) => $c->getName(), $this->em->getRepository(ServiceCategory::class)->findAll())));
    }
}
