<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\Admin\MessengerQueueController;
use App\Entity\AdminUser;
use App\Tests\DoctrineIntegrationTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\SetupableTransportInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The messenger queue admin screen's retry() and remove(), called directly on the controller
 * through the container — the same way ImportProcessCommandTest drives ImportLogController.
 *
 * Not a Codeception Cest: /admin/messenger is in maxeme.hidden_admin_pages, so HiddenAdminPageSubscriber
 * answers 404 before the controller runs. Calling the controller bypasses that routing layer; the
 * role gate inside each action is what these tests exercise.
 *
 * retry() and remove() run messenger:failed:* in-process on the same kernel, against the same
 * DBAL connection, so the rows written here are the rows those commands read and delete. Nothing
 * is mocked. DoctrineIntegrationTestCase rebuilds the database file for every test and does not
 * wrap them in a rollback, which is why there is no transaction handling here.
 */
final class MessengerQueueControllerTest extends DoctrineIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The failure transport's Doctrine table is created lazily; make it exist before any test
        // reads from it, including the one that inserts a pending row directly.
        $failed = self::getContainer()->get('messenger.transport.failed');
        if ($failed instanceof SetupableTransportInterface) {
            $failed->setup();
        }
    }

    private function controller(): MessengerQueueController
    {
        return self::getContainer()->get(MessengerQueueController::class);
    }

    private function connection(): Connection
    {
        return $this->em->getConnection();
    }

    /**
     * Logs in as a real AdminUser with the given roles, the way ImportProcessCommandTest::loginAsTechSupport() does.
     *
     * @param list<string> $roles
     */
    private function loginAs(array $roles, string $email): void
    {
        $admin = (new AdminUser())
            ->setEmail($email)
            ->setRoles($roles);
        $admin->setPassword('unused-hash');
        $this->em->persist($admin);
        $this->em->flush();

        self::getContainer()->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($admin, 'admin', $admin->getRoles()),
        );

        $session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($session);
        self::getContainer()->get('request_stack')->push($request);
    }

    private function loginAsTechSupport(): void
    {
        $this->loginAs(['ROLE_TECH_SUPPORT'], 'messenger-queue-test@example.test');
    }

    /** Puts a real SendEmailMessage into the failure transport and returns its messenger_messages id. */
    private function failedEmail(string $subject): int
    {
        /** @var TransportInterface $failed */
        $failed = self::getContainer()->get('messenger.transport.failed');

        $email = (new Email())
            ->from('queue-test@example.test')
            ->to('queue-recipient@example.test')
            ->subject($subject)
            ->text('Queued body for ' . $subject);

        $failed->send(new Envelope(new SendEmailMessage($email)));

        $id = $this->connection()->fetchOne(
            "SELECT id FROM messenger_messages WHERE queue_name = 'failed' AND body LIKE :subject ORDER BY id DESC",
            ['subject' => '%' . $subject . '%'],
        );
        self::assertNotFalse($id, 'the fixture email should have landed in the failed queue');

        return (int) $id;
    }

    private function rowExists(int $id): bool
    {
        return $this->connection()->fetchOne('SELECT COUNT(*) FROM messenger_messages WHERE id = :id', ['id' => $id]) > 0;
    }

    /** @return array<string, mixed> */
    private function decode(JsonResponse $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function testRemoveDeletesAFailedMessage(): void
    {
        $this->loginAsTechSupport();
        $id = $this->failedEmail('remove-me');

        $response = $this->controller()->remove($id, $this->connection(), self::$kernel);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Message removed.', $this->decode($response)['message']);
        self::assertFalse($this->rowExists($id), 'the failed row should be gone from messenger_messages');
    }

    public function testRetryRequeuesAFailedMessageAndHandlesItInline(): void
    {
        $this->loginAsTechSupport();
        $id = $this->failedEmail('retry-me');

        $response = $this->controller()->retry($id, $this->connection(), self::$kernel);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Message requeued.', $this->decode($response)['message']);
        self::assertFalse($this->rowExists($id), 'the retried row should no longer be in the failed queue');

        // The test env routes async to sync://, so the retried SendEmailMessage was handled inline
        // and the mailer's message logger saw exactly one email, addressed as the fixture wrote it.
        $sent = self::getContainer()->get('mailer.message_logger_listener')->getEvents()->getMessages();
        self::assertCount(1, $sent);
        self::assertInstanceOf(Email::class, $sent[0]);
        self::assertSame('retry-me', $sent[0]->getSubject());
        self::assertSame('queue-recipient@example.test', $sent[0]->getTo()[0]->getAddress());
    }

    public function testRemoveOfAMissingIdIs404(): void
    {
        $this->loginAsTechSupport();

        $response = $this->controller()->remove(999999999, $this->connection(), self::$kernel);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('Message not found.', $this->decode($response)['message']);
    }

    public function testRetryOfAMissingIdIs404(): void
    {
        $this->loginAsTechSupport();

        $response = $this->controller()->retry(999999999, $this->connection(), self::$kernel);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('Message not found.', $this->decode($response)['message']);
    }

    public function testRetryOfANonFailedMessageIs400AndLeavesItUntouched(): void
    {
        $this->loginAsTechSupport();

        $now = (new \DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        $this->connection()->insert('messenger_messages', [
            'body' => '{}',
            'headers' => '{"type":"Symfony\\\\Component\\\\Mailer\\\\Messenger\\\\SendEmailMessage"}',
            'queue_name' => 'default',
            'created_at' => $now,
            'available_at' => $now,
            'delivered_at' => null,
        ]);
        $id = (int) $this->connection()->lastInsertId();

        $response = $this->controller()->retry($id, $this->connection(), self::$kernel);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Only failed messages can be retried.', $this->decode($response)['message']);

        $row = $this->connection()->fetchAssociative('SELECT queue_name, body FROM messenger_messages WHERE id = :id', ['id' => $id]);
        self::assertNotFalse($row, 'a pending row must not be deleted by a rejected retry');
        self::assertSame('default', $row['queue_name']);
        self::assertSame('{}', $row['body']);
    }

    /** A failure the command reports (here: a tampered row Symfony refuses to decode) must reach the admin as an error, never as success. */
    public function testACommandThatFailsIsReportedAsAFailureAndTheRowStays(): void
    {
        $this->loginAsTechSupport();

        $now = (new \DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        $this->connection()->insert('messenger_messages', [
            'body' => 'not a message',
            'headers' => '{"type":"No\\\\Such\\\\Message"}',
            'queue_name' => 'failed',
            'created_at' => $now,
            'available_at' => $now,
            'delivered_at' => null,
        ]);
        $id = (int) $this->connection()->lastInsertId();

        $retry = $this->controller()->retry($id, $this->connection(), self::$kernel);
        self::assertSame(500, $retry->getStatusCode());
        self::assertStringStartsWith('Retry failed: ', $this->decode($retry)['message']);

        $remove = $this->controller()->remove($id, $this->connection(), self::$kernel);
        self::assertSame(500, $remove->getStatusCode());
        self::assertStringStartsWith('Remove failed: ', $this->decode($remove)['message']);

        self::assertTrue($this->rowExists($id), 'a failed command must leave the row where it was');
    }

    public function testSuperAdminWithoutTechSupportIsDeniedRetryAndRemove(): void
    {
        $id = $this->failedEmail('forbidden-check');
        $this->loginAs(['ROLE_SUPER_ADMIN'], 'messenger-queue-super@example.test');

        try {
            $this->controller()->retry($id, $this->connection(), self::$kernel);
            self::fail('retry() must refuse a user without ROLE_TECH_SUPPORT');
        } catch (AccessDeniedException) {
        }

        try {
            $this->controller()->remove($id, $this->connection(), self::$kernel);
            self::fail('remove() must refuse a user without ROLE_TECH_SUPPORT');
        } catch (AccessDeniedException) {
        }

        self::assertTrue($this->rowExists($id), 'a denied request must not change the failed row');
    }
}
