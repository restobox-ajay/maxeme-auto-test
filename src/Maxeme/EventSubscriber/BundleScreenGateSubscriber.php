<?php

declare(strict_types=1);

namespace App\Maxeme\EventSubscriber;

use App\Bundle\InstalledBundleDirectory;
use App\Maxeme\Security\StaffRole;
use App\Repository\BundleStatusRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Keeps the module screens the shop does not use out of sight (#816). Core's modules each ship
 * admin screens (Stripe keys, Canada Post, BC tax, fees, cart hold, news, imports, admin menu ...);
 * some only checked their own Active flag, some never did, and none was Tech-Support-only, so a
 * Super Admin could open and edit them. Every /admin page served by a module controller is
 * answered "Page not found":
 *
 *  - when the module is not Active in App Management, whoever asks (the screens that already
 *    checked their own flag, like Warehouse Operations, now agree with the ones that never did);
 *  - when the module is Active but is not one of the shop's own (maxeme.enabled_bundles), unless
 *    the user is Tech Support, who set the modules up and are the only ones to see their config.
 *
 * maxeme.tech_support_only_admin_pages does the same for a few screens of the enabled modules
 * (lot / serial tracking, tracking policies) that the shop's parts pages do not use. Not found, not
 * "forbidden", so the screens look exactly like the hidden ones (HiddenAdminPageSubscriber).
 *
 * Runs on kernel.controller: it needs the matched controller (which module serves the page) and the
 * signed-in user (the firewall has run). Only /admin pages: a module's webhook or public page is
 * authenticated by its own means.
 */
final class BundleScreenGateSubscriber implements EventSubscriberInterface
{
    private const ADMIN_PATH = '/admin';

    /**
     * @param list<string> $enabledBundles the shop's own modules (maxeme.enabled_bundles)
     * @param list<string> $techSupportOnlyPrefixes paths under these are Tech Support only
     */
    public function __construct(
        private readonly BundleStatusRepository $bundleStatuses,
        private readonly InstalledBundleDirectory $installedBundles,
        private readonly Security $security,
        #[Autowire(param: 'maxeme.enabled_bundles')]
        private readonly array $enabledBundles,
        #[Autowire(param: 'maxeme.tech_support_only_admin_pages')]
        private readonly array $techSupportOnlyPrefixes,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::CONTROLLER => ['onKernelController', 10]];
    }

    public function onKernelController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        // The same single decode the router does (see HiddenAdminPageSubscriber, #814).
        $path = rtrim(rawurldecode($event->getRequest()->getPathInfo()), '/');
        if ($path !== self::ADMIN_PATH && !str_starts_with($path, self::ADMIN_PATH . '/')) {
            return;
        }

        if ($this->isTechSupportOnly($path) && !$this->security->isGranted(StaffRole::TechSupport->value)) {
            throw new NotFoundHttpException(sprintf('No page at "%s".', $path));
        }

        $controller = $event->getController();
        $object = is_array($controller) ? ($controller[0] ?? null) : $controller;
        if (!is_object($object) || $object instanceof \Closure) {
            return;
        }

        $source = BundleStatusRepository::sourceFromClass($object::class);
        if (!$this->installedBundles->isInstalled($source)) {
            return;
        }

        if (!$this->bundleStatuses->isActive($source)) {
            throw new NotFoundHttpException(sprintf('No page at "%s": the module is not active.', $path));
        }

        if (!in_array($source, $this->enabledBundles, true) && !$this->security->isGranted(StaffRole::TechSupport->value)) {
            throw new NotFoundHttpException(sprintf('No page at "%s".', $path));
        }
    }

    private function isTechSupportOnly(string $path): bool
    {
        foreach ($this->techSupportOnlyPrefixes as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }
}
