<?php

declare(strict_types=1);

namespace App\Maxeme\Twig;

use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\EventSubscriber\PermissionEnforcementSubscriber;
use App\Maxeme\Security\Attribute\PubliclyAccessible;
use App\Maxeme\Security\Attribute\RequiresPermission;
use App\Maxeme\Security\StaffRole;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\RouterInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * {{ can_open('route_name') }}: whether the signed-in user may open that route, by the same rules
 * PermissionEnforcementSubscriber enforces (a Maxeme action's #[RequiresPermission], a core page's
 * `maxeme.rbac.core_route_permissions` entry, else Super Admin). Lets a page, core's included, hide
 * a link or button the user's role would be refused, so each role sees only what its RBAC grants.
 * {{ can_open_url(url) }} does the same for a URL already built; {{ ro_url(repairOrder) }} picks the
 * repair order link the user may open.
 */
final class RouteAccessExtension extends AbstractExtension
{
    private const CONTROLLER_NAMESPACE = 'App\\Maxeme\\Controller\\';

    /** @var array<string, string> route name => permission */
    private readonly array $corePermissions;

    /** @var array<string, bool> */
    private array $cache = [];

    /**
     * @param list<string>                $coreOpenRoutes
     * @param array<string, list<string>> $coreRoutePermissions permission => route names
     */
    public function __construct(
        private readonly Security $security,
        private readonly RouterInterface $router,
        #[Autowire(param: 'maxeme.rbac.core_open_routes')]
        private readonly array $coreOpenRoutes,
        #[Autowire(param: 'maxeme.rbac.core_route_permissions')]
        array $coreRoutePermissions,
    ) {
        $this->corePermissions = PermissionEnforcementSubscriber::byRoute($coreRoutePermissions);
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('can_open', $this->canOpen(...)),
            new TwigFunction('can_open_url', $this->canOpenUrl(...)),
            new TwigFunction('ro_url', $this->repairOrderUrl(...)),
        ];
    }

    /**
     * {{ ro_url(repairOrder) }}: where a repair order's number links for this user: the editor with
     * Work Order edit, its work order (read only) with Work Order view (the Receptionist, spec §17),
     * else null.
     */
    public function repairOrderUrl(RepairOrder $repairOrder): ?string
    {
        foreach (['maxeme_repair_order_edit', 'maxeme_repair_order_work_order'] as $route) {
            if ($this->canOpen($route)) {
                return $this->router->generate($route, ['id' => $repairOrder->getId()]);
            }
        }

        return null;
    }

    /** The same for a link already built (a GET URL on this site): false when no route matches it. */
    public function canOpenUrl(?string $url): bool
    {
        $path = $url === null ? null : parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return false;
        }
        $context = $this->router->getContext();
        $method = $context->getMethod();
        $context->setMethod('GET');
        try {
            $route = $this->router->match($path)['_route'] ?? null;
        } catch (\Throwable) {
            return false;
        } finally {
            $context->setMethod($method);
        }

        return is_string($route) && $this->canOpen($route);
    }

    public function canOpen(string $routeName): bool
    {
        return $this->cache[$routeName] ??= $this->decide($routeName);
    }

    private function decide(string $routeName): bool
    {
        $route = $this->router->getRouteCollection()->get($routeName);
        if ($route === null) {
            return false;
        }

        $controller = (string) $route->getDefault('_controller');
        if (str_starts_with($controller, self::CONTROLLER_NAMESPACE)) {
            [$class, $method] = explode('::', $controller) + [1 => '__invoke'];
            if (PermissionEnforcementSubscriber::attribute($class, $method, PubliclyAccessible::class) !== null) {
                return true;
            }
            $required = PermissionEnforcementSubscriber::attribute($class, $method, RequiresPermission::class);

            return $required !== null && $this->security->isGranted($required->permission);
        }

        if (in_array($routeName, $this->coreOpenRoutes, true)) {
            return true;
        }
        if (isset($this->corePermissions[$routeName])) {
            return $this->security->isGranted($this->corePermissions[$routeName]);
        }

        return $this->security->isGranted(StaffRole::SuperAdmin->value);
    }
}
