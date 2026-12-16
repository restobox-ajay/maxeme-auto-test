<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\Bundle\InstalledBundleDirectory;
use App\Entity\AdminUser;
use App\Maxeme\EventSubscriber\BundleScreenGateSubscriber;
use App\Maxeme\Security\StaffRole;
use App\Repository\BundleStatusRepository;
use App\Tests\DoctrineIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * #816: ~35 unused module screens (Stripe, Canada Post, tax, fees, cart hold, news, imports, admin
 * menu, tracking policies, lots / tracking worklist ...) were reachable. Owner: only Tech Support
 * may see those; block the rest. A module's screen is "Page not found" when the module is off, and
 * for anyone but Tech Support when it is not one of the shop's own modules.
 */
final class BundleScreenGateSubscriberTest extends DoctrineIntegrationTestCase
{
    private const TECH_ONLY = ['/admin/product/tracking-policies', '/admin/bundles/inventory-depth/lots', '/admin/bundles/inventory-depth/tracking'];

    /** @param list<string> $enabled */
    private function gate(string $role, array $activeModules, array $enabled = ['InventoryDepthBundle', 'ProcurementBundle']): BundleScreenGateSubscriber
    {
        $repository = $this->createStub(BundleStatusRepository::class);
        $repository->method('isActive')->willReturnCallback(static fn (string $source): bool => in_array($source, $activeModules, true));

        $installed = self::getContainer()->get(InstalledBundleDirectory::class);

        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => $attribute === $role || ($role === StaffRole::TechSupport->value && $attribute === StaffRole::SuperAdmin->value));

        return new BundleScreenGateSubscriber($repository, $installed, $security, $enabled, self::TECH_ONLY);
    }

    private function open(BundleScreenGateSubscriber $gate, string $controllerClass, string $path): void
    {
        $gate->onKernelController(new ControllerEvent(self::$kernel, self::actionOf($controllerClass), Request::create('http://localhost' . $path), HttpKernelInterface::MAIN_REQUEST));
    }

    public function testASwitchedOffModuleIs404EvenForTechSupport(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->open($this->gate(StaffRole::TechSupport->value, []), \PaymentStripeBundle\Controller\StripePaymentConfigController::class, '/admin/bundles/payments/stripe');
    }

    public function testAnActiveModuleTheShopDoesNotUseIsHiddenFromSuperAdmin(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->open($this->gate(StaffRole::SuperAdmin->value, ['PaymentStripeBundle']), \PaymentStripeBundle\Controller\StripePaymentConfigController::class, '/admin/bundles/payments/stripe');
    }

    public function testTechSupportStillOpensItWhenTheModuleIsActive(): void
    {
        $this->open($this->gate(StaffRole::TechSupport->value, ['PaymentStripeBundle']), \PaymentStripeBundle\Controller\StripePaymentConfigController::class, '/admin/bundles/payments/stripe');
        $this->addToAssertionCount(1);
    }

    public function testTheShopsOwnModuleStaysOpenToSuperAdmin(): void
    {
        $this->open($this->gate(StaffRole::SuperAdmin->value, ['ProcurementBundle']), \ProcurementBundle\Controller\Admin\VendorController::class, '/admin/bundles/procurement/vendors');
        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{string}> */
    public static function trackingPaths(): iterable
    {
        foreach (['/admin/product/tracking-policies', '/admin/product/tracking-policies/new', '/admin/bundles/inventory-depth/lots', '/admin/bundles/inventory-depth/lots/trace', '/admin/bundles/inventory-depth/tracking', '/admin/product/tracking%2Dpolicies', '/admin/bundles/inventory-depth/%6cots'] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('trackingPaths')]
    public function testTrackingScreensAreTechSupportOnlyEvenThoughTheModuleIsTheShops(string $path): void
    {
        // Open to Tech Support ...
        $this->open($this->gate(StaffRole::TechSupport->value, ['InventoryDepthBundle']), \App\Controller\Admin\TrackingPolicyController::class, $path);

        // ... 404 for a Super Admin.
        $this->expectException(NotFoundHttpException::class);
        $this->open($this->gate(StaffRole::SuperAdmin->value, ['InventoryDepthBundle']), \App\Controller\Admin\TrackingPolicyController::class, $path);
    }

    public function testAModulesWebhookOrPublicPageIsNotThisGatesBusiness(): void
    {
        $this->open($this->gate(StaffRole::SuperAdmin->value, []), \PaymentStripeBundle\Controller\StripePaymentConfigController::class, '/webhook/stripe');
        $this->addToAssertionCount(1);
    }

    /**
     * The real routes: every /admin screen served by a module outside the shop's list, and the
     * tracking screens, is "not found" for a Super Admin and open to Tech Support, with every
     * module Active. This is the ticket's list (Stripe, Canada Post, BC / Canada tax, fees, cart
     * hold, news, imports, admin menu, tracking policies, lots, tracking worklist ...).
     */
    public function testEveryUnusedModuleScreenInTheRealRoutesIsTechSupportOnly(): void
    {
        $container = self::getContainer();
        $enabled = $container->getParameter('maxeme.enabled_bundles');
        $installed = $container->get(InstalledBundleDirectory::class)->sources();
        $container->get(BundleStatusRepository::class)->activateAll($installed);
        $this->em->flush();

        $gate = $container->get(BundleScreenGateSubscriber::class);
        $checked = [];
        foreach ($container->get(RouterInterface::class)->getRouteCollection() as $name => $route) {
            $path = rtrim((string) preg_replace('/\{[^}]+\}/', '1', $route->getPath()), '/');
            $class = explode('::', (string) $route->getDefault('_controller'))[0];
            if (!str_starts_with($path, '/admin') || !class_exists($class)) {
                continue;
            }
            $source = BundleStatusRepository::sourceFromClass($class);
            $unusedModule = in_array($source, $installed, true) && !in_array($source, $enabled, true);
            $tracking = (bool) array_filter(self::TECH_ONLY, static fn (string $prefix): bool => $path === $prefix || str_starts_with($path, $prefix . '/'));
            if (!$unusedModule && !$tracking) {
                continue;
            }
            $checked[$source] = ($checked[$source] ?? 0) + 1;

            $this->signInAs(StaffRole::SuperAdmin);
            try {
                $this->openReal($gate, $class, $path);
                self::fail(sprintf('%s (%s) is open to a Super Admin.', $name, $path));
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }

            $this->signInAs(StaffRole::TechSupport);
            $this->openReal($gate, $class, $path);
        }

        foreach (['PaymentStripeBundle', 'ShippingCanadaPostBundle', 'TaxBCBundle', 'TaxCanadaSimpleBundle', 'CartHoldBundle', 'NewsBundle', 'AdminMenuBundle', 'FeeBCTireBundle', 'Number1ProductImportBundle'] as $module) {
            self::assertArrayHasKey($module, $checked, $module . ' screens were not found among the routes.');
        }
        self::assertArrayHasKey('App', $checked, 'the tracking policy screens were not found among the routes.');
    }

    /** A callable on the (constructor-less) controller: the gate only looks at its class. */
    private static function actionOf(string $controllerClass): array
    {
        $class = new \ReflectionClass($controllerClass);
        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (!$method->isConstructor() && !$method->isStatic() && !$method->isAbstract() && $method->getDeclaringClass()->getName() === $class->getName()) {
                return [$class->newInstanceWithoutConstructor(), $method->getName()];
            }
        }

        throw new \LogicException($controllerClass . ' has no action.');
    }

    private function signInAs(StaffRole $role): void
    {
        $user = (new AdminUser())->setEmail('staff@example.invalid')->setPassword('x')->setRoles([$role->value]);
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'admin', $user->getRoles()));
    }

    private function openReal(BundleScreenGateSubscriber $gate, string $controllerClass, string $path): void
    {
        $this->open($gate, $controllerClass, $path);
    }
}
