<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Maxeme\Controller\ServiceCategoryController;
use App\Maxeme\Entity\ServiceCategory;
use App\Maxeme\Entity\ServiceItem;
use App\Tests\DoctrineIntegrationTestCase;

/** QA 888: a category in use by a switched-off (reactivatable) service is not deleted; a deleted (restorable) one holds it too (#940). */
final class ServiceCategoryDeleteTest extends DoctrineIntegrationTestCase
{
    private function delete(ServiceCategory $category): int
    {
        return self::getContainer()->get(ServiceCategoryController::class)->delete($category, $this->em)->getStatusCode();
    }

    public function testSwitchedOffServiceBlocksDeleteAndKeepsItsCategory(): void
    {
        $category = (new ServiceCategory())->setName('Brakes');
        $service = (new ServiceItem())->setName('Brake pads')->setCategory($category);
        $this->em->persist($category);
        $this->em->persist($service);
        $this->em->flush();
        $service->setActive(false);
        $this->em->flush();

        self::assertSame(409, $this->delete($category));
        $this->em->clear();
        self::assertNotNull($this->em->getRepository(ServiceItem::class)->findOneBy(['name' => 'Brake pads'])->getCategory(), 'still in its category, so switching it back on is whole');
        self::assertNotNull($this->em->getRepository(ServiceCategory::class)->findOneBy(['name' => 'Brakes']));
    }

    /** #940: a service removed with the Delete button can be restored, so it holds its category too. */
    public function testDeletedServiceBlocksDeleteAndKeepsItsCategory(): void
    {
        $category = (new ServiceCategory())->setName('Brakes');
        $service = (new ServiceItem())->setName('Old service')->setCategory($category);
        $this->em->persist($category);
        $this->em->persist($service);
        $this->em->flush();
        $service->deactivate();
        $this->em->flush();

        $this->em->clear(); // as on a fresh request
        $response = self::getContainer()->get(ServiceCategoryController::class)->delete($this->em->getRepository(ServiceCategory::class)->findOneBy(['name' => 'Brakes']), $this->em);
        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('1 deleted', (string) $response->getContent());
        $this->em->clear();
        self::assertNotNull($this->em->getRepository(ServiceItem::class)->findOneBy(['name' => 'Old service'])->getCategory());
        self::assertNotNull($this->em->getRepository(ServiceCategory::class)->findOneBy(['name' => 'Brakes']));
    }

    public function testEmptyCategoryIsDeleted(): void
    {
        $category = (new ServiceCategory())->setName('Empty');
        $this->em->persist($category);
        $this->em->flush();

        self::assertSame(200, $this->delete($category));
        $this->em->clear();
        self::assertNull($this->em->getRepository(ServiceCategory::class)->findOneBy(['name' => 'Empty']));
    }

    public function testRestoredServiceStillHasItsCategory(): void
    {
        $category = (new ServiceCategory())->setName('Brakes');
        $service = (new ServiceItem())->setName('Back again')->setCategory($category);
        $this->em->persist($category);
        $this->em->persist($service);
        $this->em->flush();
        $service->deactivate();
        $this->em->flush();
        self::assertSame(409, $this->delete($category));
        $service->setActive(true);
        $this->em->flush();
        $this->em->clear();
        self::assertSame('Brakes', $this->em->getRepository(ServiceItem::class)->findOneBy(['name' => 'Back again'])->getCategory()->getName());
    }
}
