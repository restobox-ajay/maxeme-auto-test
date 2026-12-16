<?php

declare(strict_types=1);

namespace App\Maxeme\Repository;

use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\PaymentType;
use App\Maxeme\Validation\Text;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PaymentType>
 */
final class PaymentTypeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PaymentType::class);
    }

    /** @return list<PaymentType> every one, in list order (the settings list, the report's tabs) */
    public function findAllOrdered(): array
    {
        return $this->findBy([], ['position' => 'ASC', 'name' => 'ASC']);
    }

    /** @return list<PaymentType> the ones the invoice builder offers, in list order */
    public function findActive(): array
    {
        return $this->findBy(['active' => true], ['position' => 'ASC', 'name' => 'ASC']);
    }

    /** @return list<PaymentType> the active ones, plus $own (an invoice's) if it has since been switched off */
    public function findActiveOrOwn(?PaymentType $own): array
    {
        $types = $this->findActive();
        if ($own !== null && !in_array($own, $types, true)) {
            $types[] = $own;
        }

        return $types;
    }

    public function findOneByName(string $name): ?PaymentType
    {
        return $this->findOneBy(['name' => trim($name)]);
    }

    /** #856: the payment type whose name is the same as $name once case, width and odd spaces are folded away, other than $except. */
    public function findOneByFoldedName(string $name, ?PaymentType $except = null): ?PaymentType
    {
        $wanted = Text::fold($name);
        foreach ($this->findAll() as $type) {
            if ($type !== $except && Text::fold($type->getName()) === $wanted) {
                return $type;
            }
        }

        return null;
    }

    /** The position a new one takes: after the last, never past the 9999 the Order box and rule allow (#856). */
    public function nextPosition(): int
    {
        return min(PaymentType::MAX_POSITION, (int) $this->createQueryBuilder('p')->select('MAX(p.position)')->getQuery()->getSingleScalarResult() + 1);
    }

    public function countInvoices(PaymentType $type): int
    {
        return $this->getEntityManager()->getRepository(Invoice::class)->count(['paymentType' => $type]);
    }
}
