<?php

declare(strict_types=1);

namespace App\Maxeme\Concurrency;

/**
 * Someone else changed the record after the request read it (or the request carried no usable
 * version at all): nothing was done. A DomainException so existing "refuse and say why" paths catch
 * it, but controllers answering JSON map it to 409 with {@see self::RETRY_HINT}.
 */
final class StaleVersionException extends \DomainException
{
    public const RETRY_HINT = 'Reload the page to see the latest version, then submit again.';

    public static function changed(string $what): self
    {
        return new self(sprintf('%s was changed by someone else (or in another tab) after you opened it, so nothing was done. %s', $what, self::RETRY_HINT));
    }

    public static function missing(string $what): self
    {
        return new self(sprintf('This request did not say which version of %s it was made from, so nothing was done. %s', $what, self::RETRY_HINT));
    }
}
