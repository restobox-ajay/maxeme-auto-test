<?php

declare(strict_types=1);

namespace App\Maxeme\Dto;

use App\Maxeme\Accounting\Money;
use App\Maxeme\Entity\RepairOrderJob;
use App\Maxeme\Enum\WorkStatus;
use App\Maxeme\Validation\Formatted;
use App\Maxeme\Validation\InputRule;
use Symfony\Component\Validator\Constraints as Assert;

/** One service on the repair order page (jobs[n][id|service_id|name|price|lines][...]). */
final class RepairOrderJobData
{
    /** The service's id on this repair order when it was saved before; blank for a new one. */
    public ?string $id = null;

    /** The catalogue service it was picked from, or blank for one typed in. */
    #[Assert\Regex('/^\d+$/', message: 'Choose a service from the list.')]
    public ?string $serviceId = null;

    #[Assert\NotBlank(message: 'Enter the service name.')]
    #[Assert\Length(max: 255)]
    public ?string $name = null;

    /** A blank price is 0.00, as its placeholder shows (QA #23); listFromRequest fills it in. */
    #[Assert\NotBlank(message: 'Enter the service price.')]
    #[Formatted(InputRule::SignedMoney)]
    #[Assert\Range(min: -self::MAX_PRICE, max: self::MAX_PRICE, notInRangeMessage: 'A service price is at most $99,999.99 (either way). Check the amount.')]
    public ?string $price = null;

    /** QA 670: the largest service price (99999999.99 made a $336M repair order). */
    public const MAX_PRICE = 99999.99;

    /** QA 669: the price was left blank, so it is saved as 0.00 (QA #23) and the page says so. */
    public bool $priceWasBlank = false;

    /** QA #46: marked Declined on the page: on save it leaves the repair order for the declined-work list. */
    public bool $declined = false;

    /** QA #16: how many; blank is 1. */
    #[Assert\NotBlank(message: 'Enter a quantity.')]
    #[Formatted(InputRule::Quantity)]
    #[Assert\Positive(message: 'The quantity must be more than 0.')]
    public ?string $quantity = null;

    /** Who works on it: an active technician's user id, or the one already stored; blank for none (mockup 169b599). */
    #[Assert\Regex('/^\d+$/', message: 'Choose a technician from the list.')]
    public ?string $technicianId = null;

    /** Its technician's name, for the "(no longer an active technician)" choice (not posted). */
    public ?string $technicianName = null;

    /** A WorkStatus value; blank is Not started. */
    #[Assert\Choice(callback: [WorkStatus::class, 'values'], message: 'Choose a work status from the list.')]
    public ?string $workStatus = null;

    /** The service's category path, shown beside it (not saved: it is the catalogue service's). */
    public ?string $category = null;

    /** @var list<ServiceLineData> */
    public array $lines = [];

    /**
     * @param mixed $rows the posted jobs[] array
     *
     * @return list<self> the services as typed, wholly blank ones left out
     */
    public static function listFromRequest(mixed $rows): array
    {
        $jobs = [];
        foreach (PostedRows::of($rows) as $row) {
            $value = PostedRows::reader($row);

            $job = new self();
            $job->id = $value('id');
            $job->serviceId = $value('service_id');
            $job->name = $value('name');
            $job->price = $value('price');
            $job->quantity = $value('quantity');
            $job->declined = $value('declined') === '1';
            $job->category = $value('category');
            $job->technicianId = $value('technician_id');
            $job->workStatus = $value('work_status');
            $job->lines = ServiceLineData::listFromRequest($row['lines'] ?? []);
            if ($job->name === null && $job->serviceId === null && $job->price === null && $job->lines === []) {
                continue;
            }
            // QA #23: a service with no default price showed a grey "0.00" and then Save said "Enter
            // the service price". Staff read it as 0, so a blank price is the 0.00 it shows.
            $job->priceWasBlank = $job->price === null;
            $job->price ??= '0.00';
            $job->quantity ??= '1';
            // QA 671: a pasted " 2 " (a non-breaking space too) is 2.
            $job->quantity = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $job->quantity) ?? $job->quantity;
            $job->price = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $job->price) ?? $job->price;
            \App\Maxeme\Validation\FormattedInput::normalize($job);
            $jobs[] = $job;
        }

        return $jobs;
    }

    public static function fromEntity(RepairOrderJob $job): self
    {
        $data = new self();
        $data->id = (string) $job->getId();
        $data->serviceId = $job->getService()?->getId() !== null ? (string) $job->getService()->getId() : null;
        $data->name = $job->getName();
        $data->price = Money::rounded($job->getPrice());
        $data->quantity = \App\Maxeme\Accounting\Quantity::normalize($job->getQuantity());
        $data->category = $job->getService()?->getCategory()?->getPath();
        $data->technicianId = $job->getTechnician()?->getId() !== null ? (string) $job->getTechnician()->getId() : null;
        $data->technicianName = $job->getTechnician()?->getName();
        $data->workStatus = $job->getWorkStatus()->value;
        $data->lines = array_map(ServiceLineData::fromEntity(...), $job->getLines());

        return $data;
    }
}
