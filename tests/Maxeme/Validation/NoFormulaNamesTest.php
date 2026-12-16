<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Validation;

use App\Maxeme\Dto\FormData;
use App\Maxeme\Dto\LabourData;
use App\Maxeme\Dto\PaymentTypeData;
use App\Maxeme\Dto\ServiceCategoryData;
use App\Maxeme\Dto\ServiceItemData;
use App\Maxeme\Dto\ServiceReminderTemplateData;
use App\Maxeme\Dto\TaxClassData;
use App\Maxeme\Dto\TaxRateData;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * #850 (owner: "why would we have formula cells to begin with"): a name that starts with = + or @ is
 * refused where a list shows it, so it never reaches an exported spreadsheet. A leading - is not
 * refused (negative numbers, "-5% promo"), and the exports neutralise it anyway.
 */
final class NoFormulaNamesTest extends KernelTestCase
{
    /** @return iterable<string, array{class-string<FormData>, string}> */
    public static function nameForms(): iterable
    {
        foreach ([TaxClassData::class, PaymentTypeData::class, ServiceCategoryData::class, LabourData::class, ServiceItemData::class, ServiceReminderTemplateData::class, TaxRateData::class] as $class) {
            foreach (["=cmd|' /C calc'!A0", '+1+1', '@SUM(A1)'] as $name) {
                yield $class . ' ' . $name => [$class, $name];
            }
        }
    }

    /** @param class-string<FormData> $class */
    #[DataProvider('nameForms')]
    public function testANameThatStartsLikeAFormulaIsRefused(string $class, string $name): void
    {
        self::bootKernel();
        $violations = self::getContainer()->get(ValidatorInterface::class)->validate($class::fromArray(['name' => $name]));

        $messages = [];
        foreach ($violations as $violation) {
            if ($violation->getPropertyPath() === 'name') {
                $messages[] = (string) $violation->getMessage();
            }
        }
        self::assertContains('A name cannot start with =, + or @.', $messages);
    }

    /** @param class-string<FormData> $class */
    #[DataProvider('plainForms')]
    public function testOrdinaryNamesStillPass(string $class): void
    {
        self::bootKernel();
        foreach (['Oil change', '-5% promo', 'A=B', 'Tires + rims'] as $name) {
            $violations = self::getContainer()->get(ValidatorInterface::class)->validate($class::fromArray(['name' => $name]));
            foreach ($violations as $violation) {
                self::assertNotSame('A name cannot start with =, + or @.', $violation->getMessage(), $class . ': ' . $name);
            }
            $this->addToAssertionCount(1);
        }
    }

    /** @return iterable<string, array{class-string<FormData>}> */
    public static function plainForms(): iterable
    {
        foreach ([TaxClassData::class, PaymentTypeData::class, ServiceCategoryData::class, LabourData::class] as $class) {
            yield $class => [$class];
        }
    }
}
