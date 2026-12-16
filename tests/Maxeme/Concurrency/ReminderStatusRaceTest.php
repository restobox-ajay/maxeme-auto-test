<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Concurrency;

use App\Maxeme\Entity\Reminder;
/** #838: exactly one terminal status change wins. */
final class ReminderStatusRaceTest extends ConcurrencyTestCase
{
    public function testResolveAfterAnotherRequestDeclinedTheReminderIsRefused(): void
    {
        $reminder = $this->reminder();
        $version = $this->versionOfRow('maxeme_reminder', $reminder->getId());

        // The other request declines it right after this (resolve) request read it.
        $this->afterNextLoadOf(Reminder::class, fn () => $this->other->executeStatement("UPDATE maxeme_reminder SET status = 'declined', version = version + 1 WHERE id = ?", [$reminder->getId()]));

        $this->post(sprintf('/admin/reminders/%d/status', $reminder->getId()), ['status' => 'resolved', 'version' => $version]);

        self::assertSame(409, $this->browser->getResponse()->getStatusCode());
        self::assertSame('declined', $this->other->fetchOne('SELECT status FROM maxeme_reminder WHERE id = ?', [$reminder->getId()]), 'the first terminal change stands');
    }

    public function testReminderStatusWithoutAVersionIsRefused(): void
    {
        $reminder = $this->reminder();

        $this->post(sprintf('/admin/reminders/%d/status', $reminder->getId()), ['status' => 'resolved']);

        self::assertSame(409, $this->browser->getResponse()->getStatusCode());
        self::assertNotSame('resolved', $this->other->fetchOne('SELECT status FROM maxeme_reminder WHERE id = ?', [$reminder->getId()]));
    }

    public function testTwoStatusPostsFromTheSamePageOnlyTheFirstWins(): void
    {
        $reminder = $this->reminder();
        $version = $this->versionOfRow('maxeme_reminder', $reminder->getId());

        $this->post(sprintf('/admin/reminders/%d/status', $reminder->getId()), ['status' => 'resolved', 'version' => $version]);
        self::assertSame(200, $this->browser->getResponse()->getStatusCode());
        $this->post(sprintf('/admin/reminders/%d/status', $reminder->getId()), ['status' => 'declined', 'version' => $version]);

        self::assertSame(409, $this->browser->getResponse()->getStatusCode());
        self::assertSame('resolved', $this->other->fetchOne('SELECT status FROM maxeme_reminder WHERE id = ?', [$reminder->getId()]));
    }
}
