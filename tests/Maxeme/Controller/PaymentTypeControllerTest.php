<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Controller;

use App\Entity\AdminUser;
use App\Maxeme\Controller\PaymentTypeController;
use App\Maxeme\Entity\PaymentType;
use App\Maxeme\Security\StaffRole;
use App\Tests\DoctrineIntegrationTestCase;
use App\Tests\Maxeme\Support\CallsControllers;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/** #856: payment-type names are folded for uniqueness and cleaned; position is clamped; _return stays local. */
final class PaymentTypeControllerTest extends DoctrineIntegrationTestCase
{
    use CallsControllers;

    private PaymentTypeController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = (new AdminUser())->setEmail('super@example.invalid')->setPassword('x')->setRoles([StaffRole::SuperAdmin->value]);
        $this->em->persist($admin);
        $this->em->persist((new PaymentType())->setName('Credit Card'));
        $this->em->flush();
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($admin, 'admin', $admin->getRoles()));
        $this->controller = self::getContainer()->get(PaymentTypeController::class);
    }

    private function names(): array
    {
        $this->em->clear();

        return array_map(static fn (PaymentType $type): string => $type->getName(), $this->em->getRepository(PaymentType::class)->findBy([], ['id' => 'ASC']));
    }

    public function testCaseWhitespaceAndFullWidthVariantsOfAnExistingNameAreDuplicates(): void
    {
        foreach (['credit card', "Credit\u{00A0}Card", 'ＣＲＥＤＩＴ　ＣＡＲＤ', "Credit\n\tCard "] as $variant) {
            $request = $this->requestWithSession('POST', '/admin/shop-settings/payment-types', ['name' => $variant]);
            $this->controller->createPaymentType($request);

            self::assertNotSame([], $this->flashes($request, 'error'), json_encode($variant) . ' must be refused as a duplicate');
        }
        self::assertSame(['Credit Card'], $this->names());
    }

    public function testControlAndBidiCharactersAreStrippedFromANewName(): void
    {
        $request = $this->requestWithSession('POST', '/admin/shop-settings/payment-types', ['name' => "E\u{202E}-\u{200B}Transfer\0\n"]);
        $this->controller->createPaymentType($request);

        self::assertSame(['Credit Card', 'E-Transfer'], $this->names());
    }

    public function testANewTypeAfterTheLastPositionStaysWithinTheRowsOwnRule(): void
    {
        $this->em->persist((new PaymentType())->setName('Last')->setPosition(9999));
        $this->em->flush();
        $request = $this->requestWithSession('POST', '/admin/shop-settings/payment-types', ['name' => 'After']);
        $this->controller->createPaymentType($request);

        $this->em->clear();
        $after = $this->em->getRepository(PaymentType::class)->findOneBy(['name' => 'After']);
        self::assertNotNull($after);
        self::assertLessThanOrEqual(9999, $after->getPosition(), 'a position past 9999 could never be re-saved (the form rule is 1 to 4 digits)');
    }

    public function testAReturnPathWithControlCharactersIsNotFollowed(): void
    {
        foreach (["/admin/x\n", "/admin/x\r\nSet-Cookie: a=b", "/admin\\evil", "//evil.example/admin", "/admin/x\0"] as $return) {
            $request = $this->requestWithSession('POST', '/admin/shop-settings/payment-types', ['name' => 'Ret' . md5($return), '_return' => $return]);
            $response = $this->controller->createPaymentType($request);

            self::assertSame('/admin/shop-settings/payment-types', $response->getTargetUrl(), json_encode($return));
        }
        $request = $this->requestWithSession('POST', '/admin/shop-settings/payment-types', ['name' => 'Fine', '_return' => '/admin/shop-settings/payment-types?x=1']);
        self::assertSame('/admin/shop-settings/payment-types?x=1', $this->controller->createPaymentType($request)->getTargetUrl());
    }
}
