<?php

declare(strict_types=1);

namespace App\Maxeme\Dto;

use App\Maxeme\Accounting\Money;
use App\Maxeme\Entity\AbstractDocumentCharge;
use App\Maxeme\Enum\DocumentChargeKind;
use App\Maxeme\Validation\AmountTier;
use App\Maxeme\Validation\Formatted;
use App\Maxeme\Validation\InputRule;
use App\Maxeme\Validation\WithinTier;
use Symfony\Component\Validator\Constraints as Assert;

/** One custom fee or discount on the repair order or invoice page (charges[n][id|kind|label|amount]). */
final class DocumentChargeData
{
    public ?string $id = null;

    #[Assert\NotBlank(message: 'Choose Fee or Discount.')]
    #[Assert\Choice(callback: [self::class, 'kinds'], message: 'Choose Fee or Discount.')]
    public ?string $kind = null;

    #[Assert\NotBlank(message: 'Enter what the fee or discount is for.')]
    #[Assert\Length(max: 120)]
    public ?string $label = null;

    #[Assert\NotBlank(message: 'Enter the amount.')]
    #[Formatted(InputRule::Money)]
    #[WithinTier(AmountTier::Fee)]
    public ?string $amount = null;

    /**
     * @param mixed $rows the posted charges[] array
     *
     * @return list<self> the rows as typed, blank ones (no label, no amount) left out
     */
    public static function listFromRequest(mixed $rows): array
    {
        $charges = [];
        foreach (PostedRows::of($rows) as $row) {
            $value = PostedRows::reader($row);

            $charge = new self();
            $charge->id = $value('id');
            $charge->kind = $value('kind');
            $charge->label = $value('label');
            // An amount is positive; Fee or Discount says which way it goes. Task 872: a typed minus is
            // kept (not stripped), so the Money rule refuses it instead of flipping a fee into a charge.
            $charge->amount = $value('amount') !== null ? \App\Maxeme\Validation\FormattedInput::money((string) $value('amount')) : null;
            if ($charge->label === null && $charge->amount === null) {
                continue;
            }
            $charges[] = $charge;
        }

        return $charges;
    }

    public static function fromEntity(AbstractDocumentCharge $charge): self
    {
        $data = new self();
        $data->id = (string) $charge->getId();
        $data->kind = $charge->getKind()->value;
        $data->label = $charge->getLabel();
        $data->amount = Money::rounded($charge->getAmount());

        return $data;
    }

    public function getKind(): ?DocumentChargeKind
    {
        return $this->kind !== null ? DocumentChargeKind::tryFrom($this->kind) : null;
    }

    /** @return list<string> */
    public static function kinds(): array
    {
        return array_map(static fn (DocumentChargeKind $kind): string => $kind->value, DocumentChargeKind::cases());
    }
}
