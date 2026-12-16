<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Maxeme\Document\DocumentNumberEditor;
use App\Tests\DoctrineIntegrationTestCase;

/** Task 870: a custom invoice number the automatic sequence has not reached yet is refused. */
final class InvoiceCustomNumberAheadTest extends DoctrineIntegrationTestCase
{
    use InvoicingFixtures;

    public function testANumberAheadOfTheSequenceIsRefusedSoItCannotBeGivenOutTwice(): void
    {
        $first = $this->issue($this->repairOrder([['A', '1', '10.00']]));
        $second = $this->issue($this->repairOrder([['B', '1', '10.00']]));
        $editor = self::getContainer()->get(DocumentNumberEditor::class);
        $ahead = (string) ($second->getId() + 5);

        $error = $editor->changeInvoiceNumber($first, $ahead);

        self::assertNotNull($error);
        self::assertStringContainsString('ahead of the automatic invoice numbers', $error);
        self::assertNull($first->getCustomNumber(), 'nothing was saved');
    }

    public function testNumbersWithinTheSequenceAndLetteredOnesStillWork(): void
    {
        $first = $this->issue($this->repairOrder([['A', '1', '10.00']]));
        $second = $this->issue($this->repairOrder([['B', '1', '10.00']]));
        $editor = self::getContainer()->get(DocumentNumberEditor::class);
        $second->setCustomNumber('OLD-77');

        self::assertNull($editor->changeInvoiceNumber($first, (string) $second->getId()), 'a number the sequence already passed (its owner has a custom number)');
        self::assertNull($editor->changeInvoiceNumber($first, 'SHOP-9000'), 'a number that is not an automatic one');
        self::assertNull($editor->changeInvoiceNumber($first, (string) $first->getId()), 'its own automatic number');
    }
}
