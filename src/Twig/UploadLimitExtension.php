<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\UploadLimit;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** QA 874: upload forms state the largest file they accept ("5 MB"), the same limit the server enforces. */
final class UploadLimitExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [new TwigFunction('upload_max_label', static fn (?int $appCapMegabytes = null): string => UploadLimit::maxLabel($appCapMegabytes === null ? null : $appCapMegabytes * 1024 * 1024))];
    }
}
