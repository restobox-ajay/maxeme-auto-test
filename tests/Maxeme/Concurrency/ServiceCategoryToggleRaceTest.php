<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Concurrency;

use App\Maxeme\Entity\ServiceCategory;
use App\Maxeme\Enum\CategoryStatus;

/** #894 (first half): the visibility toggle is claimed by version, not read-invert-flush. */
final class ServiceCategoryToggleRaceTest extends ConcurrencyTestCase
{
    public function testToggleFromAStalePageIsRefusedInsteadOfFlippingTwice(): void
    {
        $category = (new ServiceCategory())->setName('Brakes');
        $this->em->persist($category);
        $this->em->flush();
        $version = $this->versionOfRow('maxeme_service_category', $category->getId());

        // The other request hides it right after this one read it as Visible.
        $this->afterNextLoadOf(ServiceCategory::class, fn () => $this->other->executeStatement("UPDATE maxeme_service_category SET status = 'Hidden', version = version + 1 WHERE id = ?", [$category->getId()]));

        $this->post(sprintf('/admin/service-categories/%d/toggle', $category->getId()), ['version' => $version]);

        self::assertSame(409, $this->browser->getResponse()->getStatusCode());
        self::assertSame('Hidden', $this->other->fetchOne('SELECT status FROM maxeme_service_category WHERE id = ?', [$category->getId()]));
    }

    public function testToggleWithTheCurrentVersionFlipsAndReturnsTheNextVersion(): void
    {
        $category = (new ServiceCategory())->setName('Tires');
        $this->em->persist($category);
        $this->em->flush();
        $version = $this->versionOfRow('maxeme_service_category', $category->getId());

        $this->post(sprintf('/admin/service-categories/%d/toggle', $category->getId()), ['version' => $version]);
        $first = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertSame('Hidden', $first['status']);
        $this->post(sprintf('/admin/service-categories/%d/toggle', $category->getId()), ['version' => $version]);

        self::assertSame(409, $this->browser->getResponse()->getStatusCode(), 'a second toggle from the same read is refused');
        $this->post(sprintf('/admin/service-categories/%d/toggle', $category->getId()), ['version' => $first['version']]);
        self::assertSame('Visible', json_decode((string) $this->browser->getResponse()->getContent(), true)['status']);
    }

    public function testToggleWithoutAVersionIsRefused(): void
    {
        $category = (new ServiceCategory())->setName('Glass');
        $this->em->persist($category);
        $this->em->flush();

        $this->post(sprintf('/admin/service-categories/%d/toggle', $category->getId()), []);

        self::assertSame(409, $this->browser->getResponse()->getStatusCode());
        self::assertSame(CategoryStatus::Visible->value, $this->other->fetchOne('SELECT status FROM maxeme_service_category WHERE id = ?', [$category->getId()]));
    }
}
