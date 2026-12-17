<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Controller;

use App\Maxeme\Controller\AbstractMaxemeController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** #856: a posted _return is followed only when it is a clean in-app path under /admin. */
final class SafeReturnPathTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function unsafe(): iterable
    {
        yield 'dot-segments climb out of /admin' => ['/admin/clients/../../x'];
        yield 'parent of /admin' => ['/admin/../evil'];
        yield 'trailing parent' => ['/admin/services/..'];
        yield 'current-dir segment' => ['/admin/./services'];
        yield 'encoded dot-segment' => ['/admin/%2e%2e/evil'];
        yield 'mixed encoded dot-segment' => ['/admin/.%2E/evil'];
        yield 'CRLF header injection' => ["/admin/services\r\nX-Evil: 1"];
        yield 'protocol-relative' => ['//evil.example/admin'];
        yield 'external' => ['https://evil.example/admin'];
        yield 'backslash' => ['/admin\\..\\evil'];
        yield 'not under admin' => ['/contact'];
    }

    #[DataProvider('unsafe')]
    public function testUnsafeReturnPathsAreRefused(string $path): void
    {
        self::assertFalse(AbstractMaxemeController::isSafeAdminPath($path));
    }

    /** @return iterable<string, array{string}> */
    public static function safe(): iterable
    {
        yield 'plain list' => ['/admin/services'];
        yield 'with query' => ['/admin/clients?page=2&q=a.b'];
        yield 'dots inside a segment' => ['/admin/files/report.v2.csv'];
        yield 'dots in the query only' => ['/admin/services?back=../x'];
        yield 'admin root' => ['/admin'];
    }

    #[DataProvider('safe')]
    public function testCleanInAppPathsAreFollowed(string $path): void
    {
        self::assertTrue(AbstractMaxemeController::isSafeAdminPath($path));
    }
}
