<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\Maxeme\EventSubscriber\HiddenAdminPageSubscriber;
use App\Maxeme\EventSubscriber\PermissionEnforcementSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * #814: the subscriber compared the RAW (percent-encoded) path, so /admin/%70ayment-terms or
 * /%63ontact skipped the list while the router (which decodes the path once) still matched the
 * real page. It must compare the decoded path, exactly as the router will.
 */
final class HiddenAdminPageSubscriberTest extends KernelTestCase
{
    /** @return iterable<string, array{string}> */
    public static function encodedVariantsOfHiddenPaths(): iterable
    {
        foreach ([
            '/admin/%70ayment-terms',
            '/admin/payment-terms%2F',
            '/admin/payment%2Dterms',
            '/%61dmin/order',
            '/admin/%73ettings',
            '/admin/audit-%6cog',
            '/admin/audit-%6Cog/',
            '/%63ontact',
            '/%63ontact%2f',
            '/admin/order%2Fcreate',
            '/admin/%6frder/create',
            '/admin/bundles/%70rocurement/purchase-orders',
            '/admin/bundles/inventory-depth/%62ins',
            '/admin/bundles/inventory-depth%2F',
            '/admin/%75ser/1/edit',
        ] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('encodedVariantsOfHiddenPaths')]
    public function testAnEncodedHiddenPathIs404LikeThePlainOne(string $path): void
    {
        self::bootKernel();

        $this->expectException(NotFoundHttpException::class);
        $this->dispatch($path);
    }

    /** @return iterable<string, array{string}> */
    public static function openPaths(): iterable
    {
        foreach (['/admin/%70roduct/detail/index', '/admin/bundles/procurement/vendors', '/admin/bundles/procurement/%76endors/1', '/admin/orders', '/admin/%6Frders', '/admin/login'] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('openPaths')]
    public function testEncodedPathsThatAreNotHiddenStayOpen(string $path): void
    {
        self::bootKernel();

        $this->dispatch($path);
        $this->addToAssertionCount(1);
    }

    /**
     * The audit behind #814: the 404 must never be the only protection. Every route that lives
     * under a hidden prefix is a core page (not an App\Maxeme controller that would need its own
     * #[RequiresPermission]) that is not in the open list, so PermissionEnforcementSubscriber's
     * Super Admin default applies behind the 404; and it sits under /admin so the firewall's
     * ROLE_ADMIN applies as well. The one public exception, the storefront /contact form, is listed.
     */
    public function testEveryHiddenRouteIsStillGatedBehindTheNotFound(): void
    {
        self::bootKernel();
        $c = self::getContainer();
        $hidden = $c->getParameter('maxeme.hidden_admin_pages');
        $open = $c->getParameter('maxeme.rbac.core_open_routes');
        $permitted = PermissionEnforcementSubscriber::byRoute($c->getParameter('maxeme.rbac.core_route_permissions'));

        $publicByDesign = ['customer_contact'];
        $seen = 0;
        foreach ($c->get(RouterInterface::class)->getRouteCollection() as $name => $route) {
            $probe = rtrim((string) preg_replace('/\{[^}]+\}/', '1', $route->getPath()), '/');
            if (!HiddenAdminPageSubscriber::isHidden($probe, $hidden)) {
                continue;
            }
            ++$seen;
            if (in_array($name, $publicByDesign, true)) {
                continue;
            }
            self::assertStringStartsWith('/admin', $route->getPath(), $name . ' is hidden but outside the /admin firewall');
            self::assertNotContains($name, $open, $name . ' is hidden but open to everyone');
            self::assertArrayNotHasKey($name, $permitted, $name . ' is hidden but granted to a staff permission');
            self::assertStringStartsNotWith('App\\Maxeme\\Controller\\', (string) $route->getDefault('_controller'), $name . ' is a shop controller: it needs its own RBAC audit');
        }
        self::assertGreaterThan(100, $seen);
    }

    private function dispatch(string $encodedPath): void
    {
        $kernel = self::getContainer()->get('kernel');
        // Request::create keeps the path as typed (percent-encoded), as a browser sends it.
        $request = Request::create('http://localhost' . $encodedPath);
        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        self::getContainer()->get(HiddenAdminPageSubscriber::class)->onKernelRequest($event);
    }
}
