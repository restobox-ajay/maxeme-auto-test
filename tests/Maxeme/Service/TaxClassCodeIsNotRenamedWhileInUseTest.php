<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Entity\ProductCore;
use App\Maxeme\Controller\TaxClassController;
use App\Maxeme\Entity\TaxClass;
use App\Maxeme\Entity\TaxRate;
use App\Tests\DoctrineIntegrationTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Products (and services, labour, fees) point at a Tax Class by its code, and an unknown code is taxed
 * GST + PST, so renaming the Exempt class "E" while parts use it would make them taxable. Delete is
 * refused while a class is in use (409); a change of its code is refused the same way (task 846).
 */
final class TaxClassCodeIsNotRenamedWhileInUseTest extends DoctrineIntegrationTestCase
{
    private TaxClass $exempt;
    private Session $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->exempt = (new TaxClass())->setCode('E')->setName('Exempt');
        $unused = (new TaxClass())->setCode('X')->setName('Unused')->setRates([$gst = new TaxRate(TaxRate::GST, 'GST', 5)]);
        $product = (new ProductCore())->setSku('P-1')->setName('Part')->setSalesTaxCode('E');
        array_map($this->em->persist(...), [$gst, $this->exempt, $unused, $product]);
        $this->em->flush();
    }

    public function testACodeInUseCannotBeChanged(): void
    {
        $this->post($this->exempt, 'EX', 'Exempt');

        self::assertSame('E', $this->exempt->getCode(), 'the code is unchanged');
        $this->em->clear();
        self::assertNotNull($this->em->getRepository(TaxClass::class)->findOneBy(['code' => 'E']));
        self::assertNull($this->em->getRepository(TaxClass::class)->findOneBy(['code' => 'EX']));
        self::assertStringContainsString('its code cannot be changed', implode(' ', $this->session->getFlashBag()->peek('error')));
    }

    public function testANameOnlyChangeOfAClassInUseIsStillSaved(): void
    {
        $this->post($this->exempt, 'E', 'Tax exempt');

        self::assertSame('Tax exempt', $this->exempt->getName());
        self::assertSame([], $this->session->getFlashBag()->peek('error'));
    }

    public function testACodeNothingUsesCanBeChanged(): void
    {
        $unused = $this->em->getRepository(TaxClass::class)->findOneBy(['code' => 'X']);

        $this->post($unused, 'Y', 'Unused');

        self::assertSame('Y', $unused->getCode());
    }

    private function post(TaxClass $class, string $code, string $name): void
    {
        $request = new Request(request: ['code' => $code, 'name' => $name]);
        $this->session = new Session(new MockArraySessionStorage());
        $request->setSession($this->session);
        self::getContainer()->get('request_stack')->push($request);

        self::getContainer()->get(TaxClassController::class)->updateTaxClass($class, $request);
        $this->em->flush();
    }
}
