<?php

declare(strict_types=1);

namespace App\Maxeme\Controller;

use App\Maxeme\Document\DocPrefixSettings;
use App\Maxeme\Document\NextNumbers;
use App\Maxeme\Reminder\ReminderSettings;
use App\Maxeme\Settings\AdminEmailSettings;
use App\Maxeme\Dto\TaxRateData;
use App\Maxeme\Repository\TaxRateRepository;
use App\Maxeme\Security\Attribute\RequiresPermission;
use App\Maxeme\Security\Permission;
use App\Maxeme\Service\RecordWriter;
use App\Maxeme\Validation\Text;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Config › Settings, its first two tabs: Tax Rates (GST, PST: what invoices charge) and Doc Prefixes.
 * The other tabs are TaxClassController, PaymentTypeController and TechnicianController.
 */
#[Route('/admin/shop-settings', name: 'maxeme_settings')]
final class SettingsController extends AbstractMaxemeController
{
    #[Route('', name: '', methods: ['GET'])]
    #[RequiresPermission(Permission::SETTINGS)]
    public function taxRates(TaxRateRepository $taxRates): Response
    {
        return $this->render('maxeme/settings/tax_rates.html.twig', ['rates' => $taxRates->findAllOrdered()]);
    }

    /** Every rate at once (`rates[id][name|rate]`); one bad row saves none. */
    #[Route('/tax-rates', name: '_tax_rates_save', methods: ['POST'])]
    #[RequiresPermission(Permission::SETTINGS)]
    public function saveTaxRates(Request $request, TaxRateRepository $taxRates, RecordWriter $records, EntityManagerInterface $entityManager): RedirectResponse
    {
        $posted = $request->request->all('rates');
        $rows = [];
        foreach ($taxRates->findAllOrdered() as $rate) {
            $row = $posted[$rate->getId()] ?? null;
            if (!is_array($row)) {
                continue;
            }
            $data = TaxRateData::fromArray($row);
            if (($errors = $records->validate($data)) !== []) {
                $this->flashErrors($errors);

                return $this->redirectToRoute('maxeme_settings');
            }
            $rows[] = [$rate, $data];
        }

        // #852: no two taxes with the same name, and a tax is never named after another tax's code (the
        // PST row called "GST" while its read-only Code column says PST makes every invoice line ambiguous).
        $seen = [];
        $codes = [];
        foreach ($rows as [$rate]) {
            $codes[$rate->getId()] = Text::fold($rate->getCode());
        }
        foreach ($rows as [$rate, $data]) {
            $folded = Text::fold((string) $data->name);
            if (isset($seen[$folded])) {
                $this->addFlash('error', sprintf('Two taxes are named "%s". Each tax needs its own name.', $data->name));

                return $this->redirectToRoute('maxeme_settings');
            }
            $seen[$folded] = true;
            foreach ($codes as $id => $code) {
                if ($id !== $rate->getId() && $code === $folded) {
                    $this->addFlash('error', sprintf('"%s" is the code of another tax, so this tax (code %s) cannot be named that.', $data->name, $rate->getCode()));

                    return $this->redirectToRoute('maxeme_settings');
                }
            }
        }

        foreach ($rows as [$rate, $data]) {
            $data->applyTo($rate);
        }
        $entityManager->flush();
        $this->addFlash('success', 'Tax rates saved.');

        return $this->redirectToRoute('maxeme_settings');
    }

    #[Route('/doc-prefixes', name: '_prefixes', methods: ['GET'])]
    #[RequiresPermission(Permission::SETTINGS)]
    public function docPrefixes(DocPrefixSettings $prefixes, NextNumbers $nextNumbers): Response
    {
        return $this->render('maxeme/settings/doc_prefixes.html.twig', [
            'prefixes' => $prefixes->definitions(),
            'values' => $prefixes->values(),
            'nextNumbers' => $nextNumbers->all(),
        ]);
    }

    /** QA #50: where invoice and repair order numbering continues (above the old system's numbers). */
    #[Route('/doc-prefixes/next-numbers', name: '_next_numbers_save', methods: ['POST'])]
    #[RequiresPermission(Permission::SETTINGS)]
    public function saveNextNumbers(Request $request, NextNumbers $nextNumbers): RedirectResponse
    {
        $next = $request->request->all('next');
        $error = $this->allScalar($next) ? $nextNumbers->save(array_map('strval', $next)) : 'The next numbers were not sent as plain numbers. Nothing was saved.';
        $this->addFlash($error === null ? 'success' : 'error', $error ?? 'Next numbers saved.');

        return $this->redirectToRoute('maxeme_settings_prefixes');
    }

    #[Route('/doc-prefixes', name: '_prefixes_save', methods: ['POST'])]
    #[RequiresPermission(Permission::SETTINGS)]
    public function saveDocPrefixes(Request $request, DocPrefixSettings $prefixes): RedirectResponse
    {
        $posted = $request->request->all('prefixes');
        $error = $this->allScalar($posted) ? $prefixes->save(array_map('strval', $posted)) : 'The prefixes were not sent as plain text. Nothing was saved.';
        $this->addFlash($error === null ? 'success' : 'error', $error ?? 'Document prefixes saved.');

        return $this->redirectToRoute('maxeme_settings_prefixes');
    }

    /** #854: a hand-tampered `prefixes[x][]=…` used to pass array_map('strval') as "Array" (and a warning). */
    private function allScalar(array $values): bool
    {
        return array_filter($values, static fn (mixed $value): bool => !is_scalar($value)) === [];
    }

    #[Route('/reminder-emails', name: '_reminder_emails', methods: ['GET'])]
    #[RequiresPermission(Permission::SETTINGS)]
    public function reminderEmails(ReminderSettings $settings): Response
    {
        return $this->render('maxeme/settings/reminder_emails.html.twig', ['bookingUrl' => $settings->bookingUrl()]);
    }

    #[Route('/reminder-emails', name: '_reminder_emails_save', methods: ['POST'])]
    #[RequiresPermission(Permission::SETTINGS)]
    public function saveReminderEmails(Request $request, ReminderSettings $settings): RedirectResponse
    {
        $error = $settings->saveBookingUrl((string) $request->request->get('booking_url', ''));
        $this->addFlash($error === null ? 'success' : 'error', $error ?? 'Reminder email settings saved.');

        return $this->redirectToRoute('maxeme_settings_reminder_emails');
    }

    #[Route('/admin-email', name: '_admin_email', methods: ['GET'])]
    #[RequiresPermission(Permission::SETTINGS)]
    public function adminEmail(AdminEmailSettings $settings): Response
    {
        return $this->render('maxeme/settings/admin_email.html.twig', ['adminEmail' => $settings->adminEmail()]);
    }

    #[Route('/admin-email', name: '_admin_email_save', methods: ['POST'])]
    #[RequiresPermission(Permission::SETTINGS)]
    public function saveAdminEmail(Request $request, AdminEmailSettings $settings): RedirectResponse
    {
        $error = $settings->save((string) $request->request->get('admin_email', ''));
        $this->addFlash($error === null ? 'success' : 'error', $error ?? 'Admin email saved.');

        return $this->redirectToRoute('maxeme_settings_admin_email');
    }
}
