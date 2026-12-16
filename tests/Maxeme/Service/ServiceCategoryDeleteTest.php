<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Maxeme\Controller\ServiceCategoryController;
use App\Maxeme\Entity\ServiceCategory;
use App\Maxeme\Entity\ServiceItem;
use App\Tests\DoctrineIntegrationTestCase;

/** QA 888: a category in use by a switched-off (reactivatable) service is not deleted; a deleted service does not hold it. */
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

    public function testOnlyDeletedServicesAreLetGoOfTheCategory(): void
    {
        $category = (new ServiceCategory())->setName('Brakes');
        $service = (new ServiceItem())->setName('Old service')->setCategory($category);
        $this->em->persist($category);
        $this->em->persist($service);
        $this->em->flush();
        $service->deactivate();
        $this->em->flush();

        $this->em->clear(); // as on a fresh request
        self::assertSame(200, $this->delete($this->em->getRepository(ServiceCategory::class)->findOneBy(['name' => 'Brakes'])));
        $this->em->clear();
        self::assertNull($this->em->getRepository(ServiceItem::class)->findOneBy(['name' => 'Old service'])->getCategory());
    }
}
