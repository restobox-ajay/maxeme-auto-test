<?php

declare(strict_types=1);

namespace App\Tests\Validation\Constraint;

use App\Validation\Constraint\ValidProductRequest;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

/** #913: Default Price (default_price) is held to the same rule as the other price boxes, with a ceiling. */
final class ProductDefaultPriceTest extends TestCase
{
    /** @return list<string> */
    private function errorsFor(string $defaultPrice): array
    {
        $violations = Validation::createValidator()->validate('Widget', new ValidProductRequest(
            sku: 'W-1', images: [], categoryId: '', entityManager: $this->createStub(EntityManagerInterface::class),
            existingProductId: null, weight: '', costPrice: '', originalPrice: '', salePrice: '', deposit: '',
            defaultPrice: $defaultPrice,
        ));
        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = (string) $violation->getMessage();
        }

        return $messages;
    }

    /** @return iterable<string, array{string}> */
    public static function refused(): iterable
    {
        foreach (['$5', 'NaN', 'INF', '0x1A', "\u{0665}", "\u{0661}\u{0662}", '1 000', '-1', '-0.01', '1e3', '1E3', 'abc', '5.5.5', '5-', '--5'] as $value) {
            yield $value => [$value];
        }
        yield 'above the ceiling' => ['99999999999'];
        yield 'one cent above the ceiling' => ['100000.00'];
        yield 'comma above the ceiling' => ['1,000,000'];
    }

    #[DataProvider('refused')]
    public function testRefusesWhatIsNotAPrice(string $value): void
    {
        $messages = $this->errorsFor($value);

        self::assertNotEmpty(array_filter($messages, static fn (string $m): bool => str_contains($m, 'Price')), sprintf('"%s" must be refused', $value));
    }

    /** @return iterable<string, array{string}> */
    public static function accepted(): iterable
    {
        foreach (['', '0', '0.00', '5', '12.5', '1,234.50', '99,999.99', '99999.99'] as $value) {
            yield sprintf('"%s"', $value) => [$value];
        }
    }

    #[DataProvider('accepted')]
    public function testAcceptsRealPricesIncludingThousandsCommas(string $value): void
    {
        self::assertSame([], $this->errorsFor($value));
    }
}
