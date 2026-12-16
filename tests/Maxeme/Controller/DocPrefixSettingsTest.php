<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Controller;

use App\Entity\AdminUser;
use App\Maxeme\Controller\AbstractMaxemeController;
use App\Maxeme\Controller\SettingsController;
use App\Maxeme\Document\DocPrefixSettings;
use App\Maxeme\Document\NextNumbers;
use App\Maxeme\Security\StaffRole;
use App\Tests\DoctrineIntegrationTestCase;
use App\Tests\Maxeme\Support\CallsControllers;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/** #854: document prefixes are unique across document types, '0' is a real prefix, non-scalars are refused, downloads are safe. */
final class DocPrefixSettingsTest extends DoctrineIntegrationTestCase
{
    use CallsControllers;

    private DocPrefixSettings $prefixes;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = (new AdminUser())->setEmail('super@example.invalid')->setPassword('x')->setRoles([StaffRole::SuperAdmin->value]);
        $this->em->persist($admin);
        $this->em->flush();
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($admin, 'admin', $admin->getRoles()));
        $this->prefixes = self::getContainer()->get(DocPrefixSettings::class);
    }

    public function testTwoDocumentTypesCannotShareAPrefix(): void
    {
        $keys = array_map(static fn ($definition) => $definition->key, $this->prefixes->definitions());
        $before = $this->prefixes->values();

        $error = $this->prefixes->save([$keys[0] => 'DOC-', $keys[1] => 'doc-']);

        self::assertNotNull($error);
        self::assertStringContainsString('DOC-', $error);
        self::assertSame($before, $this->prefixes->values(), 'nothing saved');
    }

    public function testAPrefixCannotMatchAnotherTypesPrefixThatIsNotInThisSubmission(): void
    {
        $keys = array_map(static fn ($definition) => $definition->key, $this->prefixes->definitions());
        $other = $this->prefixes->values()[$keys[1]];

        self::assertNotNull($this->prefixes->save([$keys[0] => $other]));
    }

    public function testAZeroPrefixIsStoredShownAndReported(): void
    {
        $keys = array_map(static fn ($definition) => $definition->key, $this->prefixes->definitions());

        self::assertNull($this->prefixes->save([$keys[0] => '0']));
        self::assertSame('0', $this->prefixes->values()[$keys[0]], 'shown as stored, not replaced by the default');
    }

    public function testANestedArrayPrefixIsRefusedNotStoredAsGarbage(): void
    {
        $keys = array_map(static fn ($definition) => $definition->key, $this->prefixes->definitions());
        $before = $this->prefixes->values();
        $request = $this->requestWithSession('POST', '/admin/shop-settings/doc-prefixes', ['prefixes' => [$keys[0] => ['x' => ['y']]]]);
        self::getContainer()->get(SettingsController::class)->saveDocPrefixes($request, $this->prefixes);

        self::assertNotSame([], $this->flashes($request, 'error'));
        self::assertSame($before, $this->prefixes->values());
    }

    public function testANestedArrayNextNumberIsRefused(): void
    {
        $request = $this->requestWithSession('POST', '/admin/shop-settings/doc-prefixes/next-numbers', ['next' => ['invoice' => ['1']]]);
        self::getContainer()->get(SettingsController::class)->saveNextNumbers($request, self::getContainer()->get(NextNumbers::class));

        self::assertNotSame([], $this->flashes($request, 'error'));
    }

    public function testASlashInAPrefixStillMakesAValidDownloadHeader(): void
    {
        $header = AbstractMaxemeController::attachment('PO/000012.pdf');

        self::assertStringStartsWith('attachment;', $header);
        self::assertStringNotContainsString('PO/', $header);
        self::assertStringContainsString('PO-000012.pdf', $header);
        self::assertStringContainsString('filename', AbstractMaxemeController::attachment("é\"x.pdf"));
    }
}
