<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Concurrency;

use App\Maxeme\Concurrency\VersionGuard;
use App\Maxeme\Entity\ServiceCategory;
use Symfony\Component\HttpFoundation\Request;

/** #826 family: `version[]=1` is the same clean 409 JSON as any other unusable version, never a 400 HTML page. */
final class ArrayVersionParamTest extends ConcurrencyTestCase
{
    public function testPostedReadsAnArrayWithoutThrowingAndAbsentAsNull(): void
    {
        self::assertSame(['1'], VersionGuard::posted(Request::create('/', 'POST', ['version' => ['1']])));
        self::assertNull(VersionGuard::posted(Request::create('/', 'POST', [])));
        self::assertSame('7', VersionGuard::posted(Request::create('/', 'POST', ['version' => '7'])));
    }

    public function testDeclinedWorkAddWithAnArrayVersionIs409JsonAndAddsNothing(): void
    {
        [$ro, $declined] = $this->repairOrderWithDeclinedWork();
        $this->postJson(sprintf('/admin/repair-orders/%d/declined-work/%d/add', $ro->getId(), $declined->getId()), ['version' => ['1']]);

        $this->assertCleanConflict();
        self::assertNull($this->other->fetchOne('SELECT carried_to_id FROM maxeme_declined_work WHERE id = ?', [$declined->getId()]));
    }

    public function testReminderStatusWithAnArrayVersionIs409JsonAndChangesNothing(): void
    {
        $reminder = $this->reminder();
        $before = $this->other->fetchOne('SELECT status FROM maxeme_reminder WHERE id = ?', [$reminder->getId()]);
        $this->postJson(sprintf('/admin/reminders/%d/status', $reminder->getId()), ['status' => 'resolved', 'version' => ['1']]);

        $this->assertCleanConflict();
        self::assertSame($before, $this->other->fetchOne('SELECT status FROM maxeme_reminder WHERE id = ?', [$reminder->getId()]));
    }

    public function testCategoryToggleWithAnArrayVersionIs409JsonAndDoesNotToggle(): void
    {
        $category = (new ServiceCategory())->setName('Tyres');
        $this->em->persist($category);
        $this->em->flush();
        $before = $this->other->fetchOne('SELECT status FROM maxeme_service_category WHERE id = ?', [$category->getId()]);
        $this->postJson(sprintf('/admin/service-categories/%d/toggle', $category->getId()), ['version' => ['1']]);

        $this->assertCleanConflict();
        self::assertSame($before, $this->other->fetchOne('SELECT status FROM maxeme_service_category WHERE id = ?', [$category->getId()]));
    }

    public function testAScalarVersionStillWorks(): void
    {
        $reminder = $this->reminder();
        $this->postJson(sprintf('/admin/reminders/%d/status', $reminder->getId()), ['status' => 'resolved', 'version' => (string) $this->versionOfRow('maxeme_reminder', $reminder->getId())]);

        self::assertSame(200, $this->browser->getResponse()->getStatusCode());
    }

    /** @param array<string, mixed> $params */
    private function postJson(string $path, array $params): void
    {
        $this->browser->request('POST', $path, $params + ['_token' => $this->token], [], ['HTTP_ACCEPT' => 'application/json']);
    }

    private function assertCleanConflict(): void
    {
        $response = $this->browser->getResponse();
        self::assertSame(409, $response->getStatusCode());
        self::assertJson((string) $response->getContent());
        self::assertStringContainsString('version', (string) json_decode((string) $response->getContent(), true)['message']);
    }
}
