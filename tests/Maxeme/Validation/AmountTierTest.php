<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Validation;

use App\Maxeme\Dto\DocumentChargeData;
use App\Maxeme\Dto\RepairOrderJobData;
use App\Maxeme\Dto\ServiceLineData;
use App\Maxeme\Validation\AmountTier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

/** #806: one set of money / quantity ceilings, used by every line and fee validation. */
final class AmountTierTest extends TestCase
{
    #[DataProvider('limits')]
    public function testExceedsIsExactAtTheCeiling(AmountTier $tier, string $atMax, string $overMax): void
    {
        self::assertFalse($tier->exceeds($atMax));
        self::assertFalse($tier->exceeds('-' . $atMax), 'either sign');
        self::assertTrue($tier->exceeds($overMax));
        self::assertTrue($tier->exceeds('-' . $overMax));
        self::assertFalse($tier->exceeds(null));
        self::assertFalse($tier->exceeds('abc'), 'a non-number is the format rule\'s to refuse');
    }

    public static function limits(): iterable
    {
        yield 'line price' => [AmountTier::LinePrice, '99999.99', '100000.00'];
        yield 'quantity' => [AmountTier::Quantity, '9999.99', '10000.00'];
        yield 'fee' => [AmountTier::Fee, '99999.99', '100000.00'];
        yield 'line total' => [AmountTier::LineTotal, '9999999.99', '10000000.00'];
        yield 'document total' => [AmountTier::DocumentTotal, '99999999.99', '100000000.00'];
    }

    public function testTheTiersNestSoSmallPiecesCannotOverflowTheTotalColumn(): void
    {
        self::assertLessThan(AmountTier::DocumentTotal->maxCents(), AmountTier::LineTotal->maxCents());
        self::assertLessThanOrEqual(AmountTier::DocumentTotal->maxCents(), AmountTier::LinePrice->maxCents());
    }

    /** The exact payloads of the ticket: 99999.99 x 99999.99, a 99,999,999.99 fee. */
    public function testTheTicketPayloadsAreRefusedByTheDtos(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        $job = new RepairOrderJobData();
        $job->name = 'Big';
        $job->price = '99999.99';
        $job->quantity = '99999.99';
        $messages = array_map(static fn ($v) => $v->getPropertyPath() . ': ' . $v->getMessage(), iterator_to_array($validator->validate($job)));
        self::assertContains('quantity: ' . AmountTier::Quantity->message(), $messages, 'quantity 99999.99 is over the tier');

        $line = new ServiceLineData();
        $line->type = 'labour';
        $line->quantity = '99999.99';
        $line->unitPrice = '99999.99';
        $messages = array_map(static fn ($v) => $v->getPropertyPath() . ': ' . $v->getMessage(), iterator_to_array($validator->validate($line)));
        self::assertContains('quantity: ' . AmountTier::Quantity->message(), $messages);

        $fee = new DocumentChargeData();
        $fee->kind = 'fee';
        $fee->label = 'Fee';
        $fee->amount = '99999999.99';
        $messages = array_map(static fn ($v) => $v->getPropertyPath() . ': ' . $v->getMessage(), iterator_to_array($validator->validate($fee)));
        self::assertContains('amount: ' . AmountTier::Fee->message(), $messages);

        $fee->amount = '99999.99';
        self::assertCount(0, $validator->validate($fee), 'the ceiling itself is allowed');
    }
}
