<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use App\Twig\SafeAdminReturnExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * #856: the service form's Back/Cancel links and hidden _return render the visitor-supplied _return.
 * Only a clean /admin path may survive; anything else must render the fallback, never the raw value.
 */
final class SafeAdminReturnExtensionTest extends TestCase
{
    private function render(mixed $value): string
    {
        $twig = new Environment(new ArrayLoader(['t' => '{{ safe_admin_return(v) ?: "/admin/services" }}']));
        $twig->addExtension(new SafeAdminReturnExtension());

        return $twig->render('t', ['v' => $value]);
    }

    #[DataProvider('unsafe')]
    public function testUnsafeReturnRendersFallback(mixed $value): void
    {
        self::assertSame('/admin/services', $this->render($value));
    }

    public static function unsafe(): iterable
    {
        yield 'dot segments' => ['/admin/../evil'];
        yield 'encoded dot segments' => ['/admin/%2e%2e/evil'];
        yield 'protocol relative' => ['//evil.test/admin'];
        yield 'external' => ['https://evil.test/admin'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'admin lookalike' => ['/adminevil'];
        yield 'null' => [null];
        yield 'array' => [['/admin']];
    }

    public function testSafeReturnIsKept(): void
    {
        self::assertSame('/admin/clients/5?tab=services', html_entity_decode($this->render('/admin/clients/5?tab=services')));
    }

    public function testServiceFormNeverUsesBarePrefixCheck(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../templates/maxeme/service/form.html.twig');
        self::assertStringNotContainsString("starts with '/admin'", $source);
        self::assertStringContainsString('safe_admin_return(', $source);
    }
}
