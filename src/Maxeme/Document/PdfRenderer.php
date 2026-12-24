<?php

declare(strict_types=1);

namespace App\Maxeme\Document;

use App\Maxeme\Entity\Invoice;
use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Environment;

/**
 * An invoice's documents as PDF files (dompdf, as core renders its documents). The page and the
 * PDF render the same document template (maxeme/invoice/pdf.html.twig wraps it).
 *
 * dompdf's bundled fonts have no Chinese glyphs; when `maxeme.pdf_font` points at an existing
 * TrueType font it is registered and used for the whole document. When it does not (QA #20: the dev
 * server had none, so "QUOTE / 報價單" printed "QUOTE / ???" and Chinese names as empty boxes), the
 * first Chinese-capable TrueType font the server already has is used instead (SYSTEM_FONTS).
 */
final class PdfRenderer
{
    public const FONT_FAMILY = 'maxeme-cjk';

    /** The same Chinese font under a second name: bold text takes its Chinese characters from here. */
    public const FONT_FAMILY_FALLBACK = 'maxeme-cjk-fallback';

    /** Chinese-capable TrueType fonts commonly installed on Linux servers, tried in order. */
    private const SYSTEM_FONTS = [
        '/usr/share/fonts/google-droid/DroidSansFallback.ttf',
        '/usr/share/fonts/google-droid-sans-fonts/DroidSansFallbackFull.ttf',
        '/usr/share/fonts/truetype/droid/DroidSansFallbackFull.ttf',
        '/usr/share/fonts/wqy-microhei/wqy-microhei.ttf',
        '/usr/share/fonts/truetype/arphic/uming.ttf',
    ];

    /** Matches the Droid font above; the project's own DejaVu Sans Bold (dompdf) is used where it is missing. */
    private const SYSTEM_BOLD_FONTS = [
        '/usr/share/fonts/google-droid/DroidSans-Bold.ttf',
    ];

    public function __construct(
        private readonly Environment $twig,
        #[Autowire(param: 'maxeme.pdf_font')]
        private readonly string $fontPath,
        #[Autowire(param: 'kernel.cache_dir')]
        private readonly string $cacheDir,
    ) {
    }

    /** A legacy invoice's document (its own templates). */
    public function render(Invoice $invoice, DocumentKind $kind): string
    {
        return $this->pdf('maxeme/invoice/pdf.html.twig', ['invoice' => $invoice, 'kind' => $kind]);
    }

    /** An invoice, quote or work order (maxeme/document/ templates). */
    public function renderDocument(PrintedDocument $document): string
    {
        return $this->pdf('maxeme/document/pdf.html.twig', ['document' => $document], sprintf('%s · %s', $document->number, $document->clientName));
    }

    /**
     * @param array<string, mixed> $context
     * @param ?string $footer who the document is for ("INV-015963 · client"), printed with "Page n of m"
     *                        at the foot of every page when it runs to more than one (QA #34: page 2 of a
     *                        long invoice had only the totals, so a loose page could not be identified)
     */
    private function pdf(string $template, array $context, ?string $footer = null): string
    {
        $fontPath = $this->font();
        $hasFont = $fontPath !== null;
        $html = $this->twig->render($template, $context + ['fontFamily' => $hasFont ? sprintf("%s', '%s", self::FONT_FAMILY, self::FONT_FAMILY_FALLBACK) : null]);

        $fontDir = $this->cacheDir . '/maxeme-dompdf-fonts';
        if (!is_dir($fontDir)) {
            mkdir($fontDir, 0775, true);
        }

        $options = new Options();
        $options->setFontDir($fontDir);
        $options->setFontCache($fontDir);
        $boldPath = $hasFont ? $this->boldFont($fontPath, $options->getRootDir()) : null;
        $options->setChroot(array_values(array_unique(array_map(dirname(...), array_filter([$fontPath ?? $this->fontPath, $boldPath])))));

        $dompdf = new Dompdf($options);
        if ($hasFont) {
            $dompdf->getFontMetrics()->registerFont(['family' => self::FONT_FAMILY, 'style' => 'normal', 'weight' => 'normal'], $fontPath);
            $dompdf->getFontMetrics()->registerFont(['family' => self::FONT_FAMILY, 'style' => 'normal', 'weight' => 'bold'], $boldPath);
            foreach (['normal', 'bold'] as $weight) {
                $dompdf->getFontMetrics()->registerFont(['family' => self::FONT_FAMILY_FALLBACK, 'style' => 'normal', 'weight' => $weight], $fontPath);
            }
        }
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $canvas = $dompdf->getCanvas();
        if ($footer !== null && $canvas->get_page_count() > 1) {
            $font = $dompdf->getFontMetrics()->getFont($hasFont ? self::FONT_FAMILY : 'helvetica');
            $canvas->page_text(36, $canvas->get_height() - 24, $footer . ' · Page {PAGE_NUM} of {PAGE_COUNT}', $font, 8, [0, 0, 0]);
        }

        return (string) $dompdf->output();
    }

    /**
     * MA-051: the bold headings printed like normal text, because the Chinese font (regular only) stood in
     * for bold too. The bold cut beside it ("…-Bold.ttf") when there is one, else a bold font with no
     * Chinese: the Chinese characters in bold text then come from FONT_FAMILY_FALLBACK, not bold.
     */
    private function boldFont(string $fontPath, string $dompdfDir): string
    {
        $beside = str_replace('-Regular.', '-Bold.', $fontPath);
        foreach ([$beside !== $fontPath ? $beside : '', ...self::SYSTEM_BOLD_FONTS, $dompdfDir . '/lib/fonts/DejaVuSans-Bold.ttf'] as $path) {
            if ($path !== '' && is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return $fontPath;
    }

    /** The configured font when it is there, else the first Chinese-capable system font, else none. */
    private function font(): ?string
    {
        foreach ([$this->fontPath, ...self::SYSTEM_FONTS] as $path) {
            if ($path !== '' && is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return null;
    }
}
