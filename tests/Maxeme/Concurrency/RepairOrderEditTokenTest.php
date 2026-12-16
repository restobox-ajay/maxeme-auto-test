<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Concurrency;

use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Enum\RepairOrderStatus;

/** #802 / #804: the RO edit token is the version, checked and claimed atomically; a missing or blank one is refused. */
final class RepairOrderEditTokenTest extends ConcurrencyTestCase
{
    public function testSaveWithAStaleEditTokenIsRefusedAndOverwritesNothing(): void
    {
        $ro = $this->repairOrder(RepairOrderStatus::Authorized);
        $payload = $this->editFormPayload($ro);
        self::assertNotSame('', (string) ($payload['edit_token'] ?? ''), 'the page carries a token');

        // Another session saves the repair order right after this request read it (after this page was opened).
        $this->afterNextLoadOf(RepairOrder::class, fn () => $this->other->executeStatement("UPDATE maxeme_repair_order SET name = 'Their newer name', version = version + 1 WHERE id = ?", [$ro->getId()]));

        $payload['name'] = 'My stale overwrite';
        $this->post(sprintf('/admin/repair-orders/%d/edit', $ro->getId()), $payload);

        self::assertSame('Their newer name', $this->other->fetchOne('SELECT name FROM maxeme_repair_order WHERE id = ?', [$ro->getId()]), 'the newer data was not overwritten');
        self::assertSame(422, $this->browser->getResponse()->getStatusCode());
    }

    public function testTwoSavesCarryingTheSameTokenOnlyTheFirstCommits(): void
    {
        $ro = $this->repairOrder(RepairOrderStatus::Authorized);
        $payload = $this->editFormPayload($ro);

        $this->post(sprintf('/admin/repair-orders/%d/edit', $ro->getId()), ['name' => 'First save'] + $payload);
        self::assertSame(302, $this->browser->getResponse()->getStatusCode());
        $this->post(sprintf('/admin/repair-orders/%d/edit', $ro->getId()), ['name' => 'Second save'] + $payload);

        self::assertSame(422, $this->browser->getResponse()->getStatusCode());
        self::assertSame('First save', $this->other->fetchOne('SELECT name FROM maxeme_repair_order WHERE id = ?', [$ro->getId()]));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('blankTokens')]
    public function testSaveWithAMissingOrBlankEditTokenIsRefused(?string $token): void
    {
        $ro = $this->repairOrder(RepairOrderStatus::Authorized);
        $payload = $this->editFormPayload($ro);
        unset($payload['edit_token']);
        if ($token !== null) {
            $payload['edit_token'] = $token;
        }
        $payload['name'] = 'Bypassed the guard';

        $this->post(sprintf('/admin/repair-orders/%d/edit', $ro->getId()), $payload);

        self::assertSame(422, $this->browser->getResponse()->getStatusCode());
        self::assertNotSame('Bypassed the guard', $this->other->fetchOne('SELECT name FROM maxeme_repair_order WHERE id = ?', [$ro->getId()]));
    }

    /** @return iterable<string, array{0: ?string}> */
    public static function blankTokens(): iterable
    {
        yield 'omitted' => [null];
        yield 'empty' => [''];
        yield 'spaces' => ['   '];
        yield 'not a version' => ['abc'];
    }
}
