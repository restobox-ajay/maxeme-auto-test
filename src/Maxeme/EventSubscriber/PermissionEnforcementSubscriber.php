<?php

declare(strict_types=1);

namespace App\Maxeme\EventSubscriber;

use App\Maxeme\Security\Attribute\PubliclyAccessible;
use App\Maxeme\Security\Attribute\RequiresPermission;
use App\Maxeme\Security\StaffRole;
use Symfony\Bundle\FrameworkBundle\Controller\RedirectController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Secure by default, for every admin page:
 *  - each action of an App\Maxeme\Controller must carry #[RequiresPermission] or
 *    #[PubliclyAccessible] (on the method or its class); an unmarked action is refused, so a new
 *    screen fails closed rather than open;
 *  - any other page under /admin (core's B2B screens and modules, hidden from the shop's menu) is
 *    Super Admin only, except the sign-in and password pages in `maxeme.rbac.core_open_routes` and
 *    the parts pages in `maxeme.rbac.core_route_permissions`, which need that shop permission.
 *    Without this, every staff role could reach them by URL, because core only checks ROLE_ADMIN,
 *    which every account has.
 *
 * Throws HttpKernel's AccessDeniedHttpException, not Security's AccessDeniedException: the firewall
 * turns the latter into a login redirect for a remember-me session, which would hide a real denial.
 */
final class PermissionEnforcementSubscriber implements EventSubscriberInterface
{
    private const CONTROLLER_NAMESPACE = 'App\\Maxeme\\Controller\\';
    private const ADMIN_PATH = '/admin';

    /** @var array<string, string> route name => the permission it needs */
    private readonly array $corePermissions;

    /**
     * @param list<string>                $coreOpenRoutes
     * @param array<string, list<string>> $coreRoutePermissions permission => route names
     */
    public function __construct(
        private readonly Security $security,
        #[Autowire(param: 'maxeme.rbac.core_open_routes')]
        private readonly array $coreOpenRoutes,
        #[Autowire(param: 'maxeme.rbac.core_route_permissions')]
        array $coreRoutePermissions,
    ) {
        $this->corePermissions = self::byRoute($coreRoutePermissions);
    }

    /**
     * @param array<string, list<string>> $coreRoutePermissions permission => route names
     *
     * @return array<string, string> route name => permission
     */
    public static function byRoute(array $coreRoutePermissions): array
    {
        $byRoute = [];
        foreach ($coreRoutePermissions as $permission => $routes) {
            foreach ($routes as $route) {
                $byRoute[$route] = $permission;
            }
        }

        return $byRoute;
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::CONTROLLER => 'onKernelController'];
    }

    public function onKernelController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $controller = $event->getController();
        [$object, $method] = is_array($controller) ? $controller : [$controller, '__invoke'];

        if (!is_object($object)) {
            return;
        }

        // The router's trailing-slash redirect (/admin/ -> /admin): it only points the browser at
        // the page, which is checked on its own; refusing it showed every role but Super Admin a 403.
        if ($object instanceof RedirectController) {
            return;
        }

        if (!str_starts_with($object::class, self::CONTROLLER_NAMESPACE)) {
            $this->guardCorePage($event);

            return;
        }

        if (self::attribute($object, $method, PubliclyAccessible::class) !== null) {
            return;
        }

        $required = self::attribute($object, $method, RequiresPermission::class);
        if ($required === null) {
            throw new AccessDeniedHttpException(sprintf('%s::%s has no #[RequiresPermission] or #[PubliclyAccessible].', $object::class, $method));
        }

        if (!$this->security->isGranted($required->permission)) {
            throw new AccessDeniedHttpException(sprintf('Missing permission "%s".', $required->permission));
        }
    }

    private function guardCorePage(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        $path = $request->getPathInfo();

        if ($path !== self::ADMIN_PATH && !str_starts_with($path, self::ADMIN_PATH . '/')) {
            return;
        }
        $route = (string) $request->attributes->get('_route');
        if (in_array($route, $this->coreOpenRoutes, true)) {
            return;
        }
        if (isset($this->corePermissions[$route])) {
            if (!$this->security->isGranted($this->corePermissions[$route])) {
                throw new AccessDeniedHttpException(sprintf('Missing permission "%s".', $this->corePermissions[$route]));
            }

            return;
        }
        if (!$this->security->isGranted(StaffRole::SuperAdmin->value)) {
            throw new AccessDeniedHttpException('Core admin pages are Super Admin only.');
        }
    }

    /**
     * The attribute on the method, else on its class.
     *
     * @template T of object
     *
     * @param class-string<T> $attributeClass
     *
     * @return T|null
     */
    public static function attribute(object|string $controller, string $method, string $attributeClass): ?object
    {
        $class = new \ReflectionClass($controller);
        $attributes = $class->hasMethod($method) ? $class->getMethod($method)->getAttributes($attributeClass) : [];
        $attributes = $attributes ?: $class->getAttributes($attributeClass);

        return $attributes === [] ? null : $attributes[0]->newInstance();
    }
}
