<?php

declare(strict_types=1);

namespace App\Maxeme\Controller;

use App\Maxeme\Dto\FormData;
use App\Maxeme\Dto\TaxClassData;
use App\Maxeme\Entity\TaxClass;
use App\Maxeme\Repository\TaxClassRepository;
use App\Maxeme\Repository\TaxRateRepository;
use App\Maxeme\Security\Attribute\RequiresPermission;
use App\Maxeme\Security\Permission;
use App\Maxeme\Service\RecordWriter;
use App\Service\SalesTaxCode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Config › Settings › Tax Classes: code, name and the taxes charged (e.g. S = GST + PST). Services,
 * labour and government fees pick one, and repair order and invoice lines are taxed by it (LineTax);
 * a class in use cannot be deleted.
 *
 * @extends AbstractSettingsListController<TaxClass>
 */
#[Route('/admin/shop-settings/tax-classes', name: 'maxeme_settings_tax_class_')]
final class TaxClassController extends AbstractSettingsListController
{
    public function __construct(
        RecordWriter $records,
        EntityManagerInterface $entityManager,
        private readonly TaxClassRepository $taxClasses,
        private readonly TaxRateRepository $taxRates,
    ) {
        parent::__construct($records, $entityManager);
    }

    #[Route('', name: 'index', methods: ['GET'])]
    #[RequiresPermission(Permission::SETTINGS)]
    public function index(): Response
    {
        return $this->renderList(['rates' => $this->taxRates->findAllOrdered()]);
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[RequiresPermission(Permission::SETTINGS)]
    public function createTaxClass(Request $request): RedirectResponse
    {
        return $this->create($request);
    }

    #[Route('/{id}', name: 'update', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::SETTINGS)]
    public function updateTaxClass(#[MapEntity] TaxClass $taxClass, Request $request): RedirectResponse
    {
        return $this->update($taxClass, $request);
    }

    #[Route('/{id}/delete', name: 'delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::SETTINGS)]
    public function deleteTaxClass(#[MapEntity] TaxClass $taxClass): JsonResponse
    {
        return $this->remove($taxClass);
    }

    protected function all(): array { return $this->taxClasses->findAllOrdered(); }
    protected function newRecord(): object { return new TaxClass(); }
    protected function formData(Request $request): FormData { return TaxClassData::fromRequest($request); }
    protected function routePrefix(): string { return 'maxeme_settings_tax_class_'; }
    protected function template(): string { return 'maxeme/settings/tax_classes.html.twig'; }

    /** @param TaxClassData $data */
    protected function check(object $record, FormData $data): array
    {
        // #852: the legacy product tax-code mapping reads 0, 5, L, GST, PST and EXEMPT as other codes (SalesTaxCode),
        // so a class coded so would be stored under a different one (a product coded 0 saved as Exempt).
        $code = (string) $data->code;
        if (strcasecmp(SalesTaxCode::normalize($code), $code) !== 0) {
            return ['code' => sprintf('The code %s is read as %s by the product tax codes, so it cannot be used. Pick another code.', strtoupper($code), SalesTaxCode::normalize($code))];
        }

        $taken = $this->taxClasses->findOneByCode((string) $data->code);
        if ($taken !== null && $taken !== $record) {
            return ['code' => sprintf('The code %s is already used by %s.', strtoupper((string) $data->code), $taken->getName())];
        }

        // Products, services, labour and fees point at a class by its code: renaming one in use would orphan them
        // (an unknown code is taxed GST + PST), so a code in use is never changed.
        if ($record->getId() !== null && strtoupper(trim((string) $data->code)) !== $record->getCode()) {
            $uses = $this->taxClasses->describeUses($record);
            if ($uses !== '') {
                return ['code' => sprintf('%s is used by %s, so its code cannot be changed. Give them another tax class first.', $record->getName(), $uses)];
            }
        }

        $rates = $data->rateIds !== [] ? $this->taxRates->findBy(['id' => $data->rateIds]) : [];
        if (count($rates) !== count(array_unique($data->rateIds))) {
            return ['rateIds' => 'Choose the taxes from the list.'];
        }
        $record->setRates($rates);

        return [];
    }

    protected function inUse(object $record): ?string
    {
        $uses = $this->taxClasses->describeUses($record);

        return $uses !== '' ? sprintf('%s is used by %s, so it cannot be deleted. Give them another tax class first.', $record->getName(), $uses) : null;
    }
}
