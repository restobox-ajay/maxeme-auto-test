<?php

declare(strict_types=1);

namespace App\Tests\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * #810: an X-HTTP-Method-Override: GET header on a POST made isMethodSafe() true, so the CSRF check
 * (which skips safe methods) was bypassed. The CSRF guard must key off the real HTTP method.
 */
final class MethodOverrideIsOffTest extends KernelTestCase
{
    /** @return iterable<string, array{string}> */
    public static function overrides(): iterable
    {
        foreach (['GET', 'HEAD', 'get', 'TRACE', 'PUT', 'DELETE', 'PATCH'] as $method) {
            yield $method => [$method];
        }
    }

    #[DataProvider('overrides')]
    public function testTheHeaderNeverChangesThePostMethod(string $override): void
    {
        self::bootKernel();

        $request = Request::create('/admin/anything', 'POST');
        $request->headers->set('X-HTTP-Method-Override', $override);

        self::assertSame('POST', $request->getMethod());
        self::assertFalse($request->isMethodSafe(), 'a POST must never be treated as safe (CSRF skips safe methods)');
    }

    public function testTheMethodParameterIsNotHonouredEither(): void
    {
        self::bootKernel();

        $request = Request::create('/admin/anything', 'POST', ['_method' => 'GET']);

        self::assertSame('POST', $request->getMethod());
    }
}
