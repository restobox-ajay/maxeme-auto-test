<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Controller;

use App\Entity\AdminUser;
use App\Maxeme\Controller\InvoiceController;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\Vehicle;
use App\Maxeme\Security\StaffRole;
use App\Tests\DoctrineIntegrationTestCase;
use App\Tests\Maxeme\Support\CallsControllers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/** #884: the invoice remark is validated BEFORE it is stored; bad input is a 4xx and writes nothing. */
final class InvoiceRemarkTest extends DoctrineIntegrationTestCase
{
    use CallsControllers;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = (new AdminUser())->setEmail('super@example.invalid')->setPassword('x')->setRoles([StaffRole::SuperAdmin->value]);
        $client = (new Client())->setFirstName('Dan')->setLastName('Kovac');
        $vehicle = (new Vehicle($client))->setYear(2016)->setManufacturer('Honda')->setModel('Civic');
        $this->invoice = Invoice::forClient($client, $vehicle, 5, 7);
        $this->invoice->setAdminNote('original');
        array_map($this->em->persist(...), [$admin, $client, $vehicle, $this->invoice]);
        $this->em->flush();
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($admin, 'admin', $admin->getRoles()));
    }

    private function remark(mixed $note): Response
    {
        $request = $this->requestWithSession('POST', '/admin/invoices/x/remark', ['admin_note' => $note]);
        $request->headers->set('Accept', 'application/json');

        return self::getContainer()->get(InvoiceController::class)->remark($this->invoice, $request, self::getContainer()->get(EntityManagerInterface::class));
    }

    private function stored(): ?string
    {
        $this->em->clear();

        return $this->em->getRepository(Invoice::class)->find($this->invoice->getId())->getAdminNote();
    }

    public function testInvalidUtf8IsRefusedWith422AndNothingIsStored(): void
    {
        $response = $this->remark("ZZ \xff\xfe bad");

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('original', $this->stored(), 'the corrupt bytes were flushed before the response failed (500) in #884');
    }

    public function testANulByteIsStrippedNotStored(): void
    {
        $response = $this->remark("a\0b");

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('ab', $this->stored());
    }

    public function testAnArrayAndAnOversizedRemarkAreRefused(): void
    {
        self::assertSame(422, $this->remark(['x'])->getStatusCode());
        self::assertSame(422, $this->remark(str_repeat('x', 2001))->getStatusCode());
        self::assertSame('original', $this->stored());
    }
}
