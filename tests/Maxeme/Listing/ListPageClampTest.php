<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Listing;

use App\Maxeme\Entity\Client;
use App\Maxeme\Listing\ListQuery;
use App\Maxeme\Listing\SearchTerm;
use App\Maxeme\Repository\ClientRepository;
use App\Tests\DoctrineIntegrationTestCase;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;

/** #822: a page past the end is the last page, and the footer never reads start > end. */
final class ListPageClampTest extends DoctrineIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        for ($i = 1; $i <= 45; ++$i) {
            $this->em->persist((new Client())->setFirstName('First' . $i)->setLastName('Last' . $i));
        }
        $this->em->flush();
    }

    public function testADatabaseListPastTheEndShowsTheLastPage(): void
    {
        $repository = self::getContainer()->get(ClientRepository::class);
        $page = $repository->findPage(SearchTerm::fromRequest(new Request()), ListQuery::fromRequest(new Request(['page' => '1000']), ['firstName', 'lastName']));

        self::assertSame(45, $page->total);
        self::assertSame(3, $page->query->page);
        self::assertCount(5, $page->items, 'the last page, not an empty one');
    }

    public function testAnOverflowingPageIsNoLongerAServerError(): void
    {
        $repository = self::getContainer()->get(ClientRepository::class);
        $page = $repository->findPage(SearchTerm::fromRequest(new Request()), ListQuery::fromRequest(new Request(['page' => '9223372036854775807']), ['firstName', 'lastName']));

        self::assertSame(3, $page->query->page);
    }

    public function testTheFooterCountNeverStartsAfterItEnds(): void
    {
        $twig = self::getContainer()->get(Environment::class);

        // The old numbers of the ticket: page 1000 of 19753 rows at 20 a page.
        $text = trim(strip_tags($twig->render('admin/_table_count.html.twig', ['total' => 19753, 'currentPage' => 1000, 'perPage' => 20, 'count' => 0])));
        self::assertSame('Showing 19753 to 19753 of 19753 entries', preg_replace('/\s+/', ' ', $text));

        $text = trim(strip_tags($twig->render('admin/_table_count.html.twig', ['total' => 45, 'currentPage' => 2, 'perPage' => 20, 'count' => 20])));
        self::assertSame('Showing 21 to 40 of 45 entries', preg_replace('/\s+/', ' ', $text));
    }
}
