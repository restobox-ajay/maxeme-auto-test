<?php

declare(strict_types=1);

namespace App\Twig;

use App\Maxeme\Controller\AbstractMaxemeController;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * safe_admin_return(value): the posted/query _return when it is a clean in-app /admin path (the same
 * rule AbstractMaxemeController::isSafeAdminPath() applies before redirecting, #856), else ''. A Back
 * or Cancel link built from _return goes through this, never a bare "starts with '/admin'" test,
 * which let /admin/../evil through.
 */
final class SafeAdminReturnExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [new TwigFunction('safe_admin_return', static fn (mixed $value): string => is_string($value) && AbstractMaxemeController::isSafeAdminPath($value) ? $value : '')];
    }
}
