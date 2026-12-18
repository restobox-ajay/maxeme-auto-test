<?php

declare(strict_types=1);

namespace App\Maxeme\Dto;

use App\Maxeme\Validation\Formatted;
use App\Maxeme\Validation\InputRule;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * One row of the invoice builder's item table: a service (with the parts it uses) or a part, picked
 * from the catalogue (`id`) or typed in. `parts` rows are [id, name, quantity].
 */
final class InvoiceItemData
{
    public const TYPE_PART = 'Parts';
    public const TYPE_SERVICE = 'Services';

    #[Assert\Choice(choices: [self::TYPE_PART, self::TYPE_SERVICE])]
    public string $type = self::TYPE_SERVICE;

    public ?int $id = null;

    #[Assert\Length(max: 255)]
    public ?string $name = null;

    /** Whole or fractional (1.5), as typed (#926): checked here, stored through Quantity::normalize(). */
    #[Assert\NotBlank(message: 'Enter a quantity.')]
    #[Formatted(InputRule::Quantity)]
    #[Assert\Range(min: 0.01, max: 99, notInRangeMessage: 'Quantities go from {{ min }} to {{ max }}.', invalidMessage: 'Enter a quantity, e.g. 1 or 1.5.')]
    public string $quantity = '1';

    /** Either sign (#632): a negative line is a refund or a prepayment. "1,250.00" and "$80" are read by FormattedInput. */
    #[Formatted(InputRule::SignedMoney)]
    public ?string $price = null;

    /** @var list<array{id: ?int, name: ?string, quantity: int}> */
    #[Assert\All([new Assert\Collection(fields: [
        'id' => new Assert\Optional(),
        'name' => new Assert\Length(max: 255),
        'quantity' => new Assert\Range(min: 1, max: 99, notInRangeMessage: 'Quantities go from {{ min }} to {{ max }}.'),
    ])])]
    public array $parts = [];

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): self
    {
        $item = new self();
        $item->type = ($row['type'] ?? '') === self::TYPE_PART ? self::TYPE_PART : self::TYPE_SERVICE;
        $item->id = self::id($row['id'] ?? null);
        $item->name = self::text($row['name'] ?? null);
        // What was typed, trimmed; a tampered array is blank (refused), never "Array".
        $item->quantity = is_scalar($row['quantity'] ?? '1') ? trim((string) ($row['quantity'] ?? '1')) : '';
        $item->price = \App\Maxeme\Validation\FormattedInput::money(self::text($row['price'] ?? null));

        foreach (is_array($row['parts'] ?? null) ? $row['parts'] : [] as $part) {
            $id = self::id($part['id'] ?? null);
            if ($id !== null) {
                $item->parts[] = ['id' => $id, 'name' => self::text($part['name'] ?? null), 'quantity' => (int) ($part['quantity'] ?? 1)];
            }
        }

        return $item;
    }

    #[Assert\Callback]
    public function validateAmounts(\Symfony\Component\Validator\Context\ExecutionContextInterface $context): void
    {
        // #926: the quantity may be fractional (1.5); a malformed one is refused by its own rules above.
        if (preg_match(\App\Maxeme\Validation\InputRule::Quantity->regex(), $this->quantity) !== 1) {
            return;
        }
        // #924: the RO form holds a line to AmountTier::LineTotal (#806); the builder did not.
        if ($this->price !== null && ($error = \App\Maxeme\Service\ServiceLineBuilder::lineTotalError($this->quantity, $this->price)) !== null) {
            $context->buildViolation($error)->atPath('price')->addViolation();
        }
    }

    /** A row nobody filled in (the builder always shows at least one). */
    public function isEmpty(): bool
    {
        return $this->id === null && $this->name === null;
    }

    public function isService(): bool
    {
        return $this->type === self::TYPE_SERVICE;
    }

    private static function id(mixed $value): ?int
    {
        // Digits only, as AbstractMaxemeController::idParam(): "1.5" or "1e3" is not an id.
        return (is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value > 0 ? (int) $value : null;
    }

    private static function text(mixed $value): ?string
    {
        // Core's rule: a tampered array is absent and control characters (NUL breaks the PDF) go.
        return \App\Service\TextInput::nullableString($value);
    }
}
