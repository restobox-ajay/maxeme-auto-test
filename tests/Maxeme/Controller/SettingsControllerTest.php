<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Controller;

use App\Entity\AdminUser;
use App\Maxeme\Controller\SettingsController;
use App\Maxeme\Controller\TaxClassController;
use App\Maxeme\Controller\TechSupportController;
use App\Maxeme\Entity\TaxClass;
use App\Maxeme\Entity\TaxRate;
use App\Maxeme\Repository\TaxRateRepository;
use App\Maxeme\Security\StaffRole;
use App\Maxeme\Service\RecordWriter;
use App\Maxeme\Settings\PageScriptsSettings;
use App\Tests\DoctrineIntegrationTestCase;
use App\Tests\Maxeme\Support\CallsControllers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/** #852: tax names, tax-class codes and the page-scripts limit. */
final class SettingsControllerTest extends DoctrineIntegrationTestCase
{
    use CallsControllers;

    private TaxRate $gst;
    private TaxRate $pst;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = (new AdminUser())->setEmail('super@example.invalid')->setPassword('x')->setRoles([StaffRole::SuperAdmin->value]);
        $this->gst = new TaxRate(TaxRate::GST, 'GST', 5);
        $this->pst = new TaxRate(TaxRate::PST, 'PST', 7);
        array_map($this->em->persist(...), [$admin, $this->gst, $this->pst]);
        $this->em->flush();
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($admin, 'admin', $admin->getRoles()));
    }

    /** @param array<int, array<string, mixed>> $rows keyed by rate id */
    private function saveRates(array $rows): array
    {
        $request = $this->requestWithSession('POST', '/admin/shop-settings/tax-rates', ['rates' => $rows]);
        self::getContainer()->get(SettingsController::class)->saveTaxRates($request, self::getContainer()->get(TaxRateRepository::class), self::getContainer()->get(RecordWriter::class), self::getContainer()->get(EntityManagerInterface::class));

        return $this->flashes($request, 'error');
    }

    private function names(): array
    {
        $this->em->clear();

        return array_map(static fn (TaxRate $rate): string => $rate->getName(), $this->em->getRepository(TaxRate::class)->findBy([], ['id' => 'ASC']));
    }

    public function testBidiZeroWidthAndNewlinesAreStrippedFromTaxNames(): void
    {
        $errors = $this->saveRates([
            $this->gst->getId() => ['name' => "G\u{202E}S\u{200B}T\n", 'rate' => '5'],
            $this->pst->getId() => ['name' => "P\nS\tT", 'rate' => '7'],
        ]);

        self::assertSame([], $errors);
        self::assertSame(['GST', 'P S T'], $this->names());
    }

    public function testTwoRowsCannotShareAName(): void
    {
        $errors = $this->saveRates([
            $this->gst->getId() => ['name' => 'GST', 'rate' => '5'],
            $this->pst->getId() => ['name' => "g\u{200B}st", 'rate' => '7'],
        ]);

        self::assertNotSame([], $errors);
        self::assertSame(['GST', 'PST'], $this->names(), 'one bad row saves none');
    }

    public function testThePstRowCannotBeNamedAfterTheGstCode(): void
    {
        $errors = $this->saveRates([
            $this->gst->getId() => ['name' => 'Federal', 'rate' => '5'],
            $this->pst->getId() => ['name' => 'GST', 'rate' => '7'],
        ]);

        self::assertNotSame([], $errors, 'its read-only Code column would still say PST');
        self::assertSame(['GST', 'PST'], $this->names());
    }

    /** @return iterable<string, array{string}> */
    public static function legacyCodes(): iterable
    {
        foreach (['0', '5', 'L', 'l', 'GST', 'pst', 'EXEMPT'] as $code) {
            yield $code => [$code];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('legacyCodes')]
    public function testATaxClassCodeCannotCollideWithTheLegacyMapping(string $code): void
    {
        $request = $this->requestWithSession('POST', '/admin/shop-settings/tax-classes', ['code' => $code, 'name' => 'Odd']);
        self::getContainer()->get(TaxClassController::class)->createTaxClass($request);

        self::assertNotSame([], $this->flashes($request, 'error'), $code);
        self::assertSame(0, $this->em->getRepository(TaxClass::class)->count(['name' => 'Odd']));
    }

    public function testAnOrdinaryTaxClassCodeStillWorks(): void
    {
        $request = $this->requestWithSession('POST', '/admin/shop-settings/tax-classes', ['code' => 'GP', 'name' => 'Both']);
        self::getContainer()->get(TaxClassController::class)->createTaxClass($request);

        self::assertSame([], $this->flashes($request, 'error'));
    }

    public function testThePageScriptsLimitCountsCharactersNotBytes(): void
    {
        $settings = self::getContainer()->get(PageScriptsSettings::class);

        // 15,000 two-byte characters: 30,000 bytes, but well inside 20,000 characters.
        self::assertNull($settings->save(str_repeat('é', 15000)));
        self::assertNotNull($settings->save(str_repeat('é', 20001)));
    }
}
