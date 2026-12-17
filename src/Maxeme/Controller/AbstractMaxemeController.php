<?php

declare(strict_types=1);

namespace App\Maxeme\Controller;

use App\Maxeme\Audit\ActivityRecorder;
use App\Maxeme\Document\DocumentKind;
use App\Maxeme\Document\DocumentMailer;
use App\Maxeme\Document\DocumentNumbers;
use App\Maxeme\Document\PdfRenderer;
use App\Maxeme\Document\PrintedDocument;
use App\Maxeme\Dto\DocumentEmailData;
use App\Maxeme\Entity\Invoice;
use App\Maxeme\Service\FieldErrors;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** What the Maxeme admin screens share. */
abstract class AbstractMaxemeController extends AbstractController
{
    /** The hidden field a modal form carries so it returns to the page (and filters) it was opened from. */
    public const RETURN_FIELD = '_return';

    /** Back to the form's `_return` page when it is an admin path; otherwise to the fallback route. */
    protected function redirectBack(Request $request, string $fallbackRoute, array $fallbackParams = []): RedirectResponse
    {
        $return = $request->request->all()[self::RETURN_FIELD] ?? '';

        if (is_string($return) && self::isSafeAdminPath($return)) {
            return $this->redirect($return);
        }

        return $this->redirectToRoute($fallbackRoute, $fallbackParams);
    }

    /**
     * #856: a `_return` is followed only when it is a plain path inside /admin: no control character (a line
     * break made a broken redirect), no backslash, no second leading slash, no scheme or host. `\z`, not `$`,
     * so a trailing newline does not slip through.
     */
    public static function isSafeAdminPath(string $path): bool
    {
        $route = strtok($path, '?');

        // No dot-segment in the path part (#856): /admin/clients/../../x passes the prefix test but the
        // browser resolves it outside /admin. Encoded dots (%2e) count too.
        return preg_match('#^/admin(?:[/?][^\x00-\x20\x7F\\\\]*)?\z#', $path) === 1 && !str_starts_with($path, '//')
            && preg_match('#(?:^|/)(?:\.|%2e){1,2}(?:/|$)#i', (string) $route) !== 1;
    }

    /**
     * A download's Content-Disposition, built by HeaderUtils (#854): a prefix such as "PO/" (a slash is allowed in
     * one, #615) made a filename that makeDisposition() refuses and that browsers read as a path, so path separators
     * become a dash and an ASCII fallback is sent beside the UTF-8 name.
     */
    public static function attachment(string $filename): string
    {
        $filename = str_replace(['/', '\\'], '-', $filename);
        $fallback = preg_replace('/[^\x20-\x7E]|[%"]/', '_', $filename) ?? 'document.pdf';

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, $fallback);
    }

    /** An optional id in the query or form ("" or anything else not a whole number: null), without getInt()'s 400 on "". */
    protected static function idParam(InputBag $bag, string $name): ?int
    {
        $value = $bag->get($name);

        return is_scalar($value) && ctype_digit((string) $value) && (int) $value > 0 ? (int) $value : null;
    }

    /** @param array<string, string> $errors */
    protected function flashErrors(array $errors): void
    {
        foreach ($errors as $message) {
            $this->addFlash('error', $message);
        }
    }

    /** A document's PDF, saved by the browser under its filename, and recorded in the Activity Log. */
    protected function downloadDocument(Invoice $invoice, DocumentKind $kind, PdfRenderer $pdf, ActivityRecorder $activity, DocumentNumbers $numbers): Response
    {
        $response = new Response($pdf->render($invoice, $kind), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => self::attachment($numbers->filename($invoice, $kind)),
        ]);
        $activity->downloaded($invoice, $kind);

        return $response;
    }

    /** The Email PDF modals: `emails` (comma-separated), then back to the page with the legacy messages. */
    protected function emailDocument(Invoice $invoice, DocumentKind $kind, Request $request, DocumentMailer $mailer): RedirectResponse
    {
        try {
            $sent = $mailer->send($invoice, $kind, (string) $request->request->get('emails', ''));
            $sent
                ? $this->addFlash('success', 'Email sent successfully!')
                : $this->addFlash('error', 'Something went wrong. Please try again later!');
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectBack($request, $kind === DocumentKind::Invoice ? 'maxeme_invoice_show' : 'maxeme_work_order_show', ['invoiceKey' => $invoice->getInvoiceKey()]);
    }

    /** An invoice, quote or work order as a PDF, saved by the browser under its filename, and recorded under its record. */
    protected function downloadPrinted(PrintedDocument $document, PdfRenderer $pdf, ActivityRecorder $activity, string $entityType, ?int $entityId): Response
    {
        $response = new Response($pdf->renderDocument($document), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => self::attachment($document->filename()),
        ]);
        $activity->downloadedDocument($document, $entityType, $entityId);

        return $response;
    }

    /**
     * "Save and Email": a page to write the email (To, Cc, Subject, Message, as Zoho Books has it),
     * the document attached as a PDF. Sent, it goes back to $backUrl and runs $onSent.
     *
     * @param callable(): void|null $onSent
     */
    protected function emailPrinted(
        PrintedDocument $document,
        Request $request,
        DocumentMailer $mailer,
        ValidatorInterface $validator,
        string $shopName,
        string $entityType,
        ?int $entityId,
        string $backUrl,
        ?callable $onSent = null,
    ): Response {
        $data = DocumentEmailData::forDocument($document, $shopName);
        $errors = [];

        if ($request->isMethod('POST')) {
            $data = DocumentEmailData::fromRequest($request);
            $errors = FieldErrors::from($validator->validate($data));
            if ($errors === []) {
                try {
                    if ($mailer->sendDocument($document, $data, $entityType, $entityId)) {
                        if ($onSent !== null) {
                            $onSent();
                        }
                        $this->addFlash('success', sprintf('%s emailed.', $document->emailSubject()));

                        return $this->redirect($backUrl);
                    }
                    $this->addFlash('error', 'The email could not be sent. Please try again later.');
                } catch (\InvalidArgumentException $exception) {
                    $errors['to'] = $exception->getMessage() === 'This field is required.' ? 'Enter who the email goes to.' : 'Enter valid email addresses, separated by commas.';
                }
            }
        }

        return $this->render('maxeme/document/email.html.twig', [
            'document' => $document,
            'data' => $data,
            'errors' => $errors,
            'backUrl' => $backUrl,
        ], new Response('', $errors !== [] ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
