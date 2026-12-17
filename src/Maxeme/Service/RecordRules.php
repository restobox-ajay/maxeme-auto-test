<?php

declare(strict_types=1);

namespace App\Maxeme\Service;

use App\Maxeme\Dto\ClientData;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\ServiceCategory;
use App\Maxeme\Entity\ServiceItem;
use App\Maxeme\Entity\ServiceReminderTemplate;
use App\Maxeme\Entity\Vehicle;
use App\Maxeme\Validation\ContactFormat;
use App\Maxeme\Validation\Text;
use App\Maxeme\Validation\TextTier;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The "no two of the same" rules of the people and set-up screens (audit fixes 8b30420 / 34181b0):
 * each returns why a save is refused, or null when it may go ahead.
 */
final class RecordRules
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * A client the form would duplicate: the same email, the same phone number (its last ten digits),
     * or, when adding, the same first and last name with no email or phone to tell them apart. What the
     * client already holds is never a new clash.
     */
    public function clientDuplicate(ClientData $data, ?Client $self = null): ?string
    {
        // QA #32: a number shared on purpose (family, company) is saved when "Shared phone number" is ticked.
        $sharedPhoneOk = $data->sharedPhoneOk;
        $email = mb_strtolower(trim((string) $data->email));
        if ($self !== null && $email === mb_strtolower(trim((string) $self->getEmail()))) {
            $email = '';
        }
        $had = $self !== null ? array_map(ContactFormat::phoneKey(...), $self->getPhones()) : [];
        $phones = array_values(array_filter(array_unique(array_map(ContactFormat::phoneKey(...), [$data->phone1, $data->phone2, $data->phone3, $data->phone4])), static fn (string $key): bool => $key !== '' && !in_array($key, $had, true)));
        $name = $data->firstName !== null && $data->lastName !== null ? mb_strtolower(trim($data->firstName) . ' ' . trim($data->lastName)) : '';
        if ($email === '' && $phones === [] && ($self !== null || $name === '')) {
            return null;
        }

        $rows = $this->entityManager->createQueryBuilder()
            ->select('c.id', 'c.firstName', 'c.lastName', 'c.preferredName', 'c.email', 'c.phone1', 'c.phone2', 'c.phone3', 'c.phone4', 'c.active')
            ->from(Client::class, 'c')
            ->getQuery()->getArrayResult();
        $found = static function (string $by, callable $match) use ($rows, $self): ?string {
            foreach ($rows as $row) {
                if (($self === null || $row['id'] !== $self->getId()) && $match($row)) {
                    $label = \App\Maxeme\Validation\PersonName::join($row['firstName'], $row['lastName']) ?: ($row['preferredName'] ?: 'Client #' . $row['id']);

                    return sprintf('%s already exists with the same %s: open that client instead%s.', $label, $by, $row['active'] ? '' : ' (it is inactive: open its profile to reactivate it)');
                }
            }

            return null;
        };

        return ($email !== '' ? $found('email', static fn (array $row): bool => mb_strtolower(trim((string) $row['email'])) === $email) : null)
            ?? ($phones !== [] && !$sharedPhoneOk ? self::sharedHint($found('phone number', static fn (array $row): bool => array_intersect($phones, array_map(ContactFormat::phoneKey(...), [$row['phone1'], $row['phone2'], $row['phone3'], $row['phone4']])) !== [])) : null)
            ?? ($self === null && $email === '' && $phones === [] && $name !== '' ? $found('name (and no email or phone to tell them apart)', static fn (array $row): bool => mb_strtolower(trim((string) $row['firstName']) . ' ' . trim((string) $row['lastName'])) === $name) : null);
    }

    /** QA #32: how to save a number that is shared on purpose. */
    private static function sharedHint(?string $message): ?string
    {
        return $message !== null ? $message . ' If the number is shared (family, company), tick "Shared phone number" and save again.' : null;
    }

    /** One VIN, one vehicle (a vehicle without a VIN is fine; the VIN the vehicle already holds is left alone). */
    public function vinTaken(?string $vin, ?Vehicle $self = null): ?string
    {
        $vin = strtoupper(trim((string) $vin));
        if ($vin === '' || ($self !== null && strtoupper(trim((string) $self->getVin())) === $vin)) {
            return null;
        }
        // QA #30: an inactive vehicle (sold, or deleted) does not hold its VIN: the car sold and entered
        // again for its new owner is allowed, and the old record keeps the past owner's history.
        $other = $this->entityManager->getRepository(Vehicle::class)->createQueryBuilder('v')
            ->andWhere('UPPER(TRIM(v.vin)) = :vin')->setParameter('vin', $vin)
            ->andWhere('v.active = true')
            ->andWhere('v.id <> :self')->setParameter('self', $self?->getId() ?? 0)
            ->setMaxResults(1)->getQuery()->getOneOrNullResult();
        if ($other === null) {
            return null;
        }

        return sprintf('The VIN %s is already on %s (%s): open that vehicle instead of adding another. If the car was sold, open that vehicle and press Mark Sold first.', $vin, $other->getFullName() ?: 'vehicle #' . $other->getId(), $other->getClient()->getFullName());
    }

    /**
     * QA #39: a name taken by an inactive service was refused while the service showed nowhere (the
     * list and the picker show active services only), so staff could neither use nor re-create it.
     * The message now says it is inactive and where to turn it back on.
     */
    public function serviceNameTaken(?string $name, ?ServiceItem $self): ?string
    {
        $taken = $this->nameTaken(ServiceItem::class, 's', $name, $self, 'service');
        if ($taken === null) {
            return null;
        }
        $query = $this->entityManager->getRepository(ServiceItem::class)->createQueryBuilder('s')
            ->select('COUNT(s.id)')
            ->andWhere('LOWER(TRIM(s.name)) = :name')->setParameter('name', mb_strtolower(trim((string) $name)))
            ->andWhere('s.active = true');
        if ($self !== null && $self->getId() !== null) {
            $query->andWhere('s.id <> :self')->setParameter('self', $self->getId());
        }

        return (int) $query->getQuery()->getSingleScalarResult() > 0
            ? $taken
            : sprintf('There is already a service named "%s", but it is inactive: set the Services list filter to Inactive, find it and turn it on.', trim((string) $name));
    }

    /** Within the same parent category. */
    public function categoryNameTaken(?string $name, ?ServiceCategory $parent, ?ServiceCategory $self): ?string
    {
        return $this->nameTaken(ServiceCategory::class, 'c', $name, $self, $parent !== null ? 'category under ' . $parent->getName() : 'top-level category', static fn ($query) => $parent !== null
            ? $query->andWhere('c.parent = :parent')->setParameter('parent', $parent)
            : $query->andWhere('c.parent IS NULL'));
    }

    public function templateNameTaken(?string $name, ?ServiceReminderTemplate $self): ?string
    {
        return $this->nameTaken(ServiceReminderTemplate::class, 't', $name, $self, 'reminder template');
    }

    /**
     * @param class-string $class
     * @param (callable(\Doctrine\ORM\QueryBuilder): \Doctrine\ORM\QueryBuilder)|null $scope
     */
    private function nameTaken(string $class, string $alias, ?string $name, ?object $self, string $what, ?callable $scope = null): ?string
    {
        // #894: compare the name as it will be stored (invisible / zero-width characters and odd spaces
        // removed), not as typed, so "Brakes" and "Brakes<U+200B>" are the same name.
        [$cleaned] = Text::clean($name, TextTier::Name);
        $name = trim((string) ($cleaned ?? $name));
        if ($name === '') {
            return null;
        }
        $query = $this->entityManager->getRepository($class)->createQueryBuilder($alias)
            ->select('COUNT(' . $alias . '.id)')
            ->andWhere(sprintf('LOWER(TRIM(%s.name)) = :name', $alias))->setParameter('name', mb_strtolower($name));
        if ($self !== null && $self->getId() !== null) {
            $query->andWhere(sprintf('%s.id <> :self', $alias))->setParameter('self', $self->getId());
        }
        if ($scope !== null) {
            $query = $scope($query);
        }

        return (int) $query->getQuery()->getSingleScalarResult() > 0 ? sprintf('There is already a %s named "%s".', $what, $name) : null;
    }
}
