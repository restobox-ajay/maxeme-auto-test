<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Deploy\DeployKeyGenerator;
use App\Deploy\SystemUpdater;
use App\Service\AuditLogger;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * One-click deploy and update: the browser front end of bin/rbx-install.sh. Shows the installed code, the last update and the last
 * check, starts `check`, `update` or `rollback` detached through {@see SystemUpdater}, and generates the read-only deploy key. Tech
 * Support only (the highest role): replacing the running code is a maintainer power. CSRF is enforced for every POST here by
 * App\EventSubscriber\CsrfProtectionSubscriber, the same as everywhere else in the admin; the forms carry {{ csrf_field() }}.
 */
#[Route('/admin/system/update')]
final class SystemUpdateController extends AbstractAdminController
{
    public function __construct(
        private readonly SystemUpdater $updater,
        private readonly DeployKeyGenerator $deployKey,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    #[Route('', name: 'admin_system_update', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyAccessUnlessGranted('ROLE_TECH_SUPPORT');

        $publicKey = $this->deployKey->publicKey();

        return $this->render('admin/system/update.html.twig', [
            'current' => $this->updater->currentLabel(),
            'previous' => $this->updater->previousLabel(),
            'problem' => $this->updater->startProblem(),
            'running' => $this->updater->isActive(),
            'status' => $this->updater->status(),
            'last' => $this->updater->lastUpdate(),
            'check' => $this->updater->lastCheck(),
            'checking' => $this->updater->isChecking(),
            'logTail' => $this->updater->logTail(),
            'sshCommand' => $this->updater->sshCommand(),
            'keyExists' => $this->deployKey->exists(),
            'keyTooOpen' => $this->deployKey->isTooOpen(),
            'publicKey' => $publicKey,
            'fingerprint' => $publicKey !== null ? DeployKeyGenerator::fingerprint($publicKey) : null,
        ]);
    }

    #[Route('/start', name: 'admin_system_update_start', methods: ['POST'])]
    public function start(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_TECH_SUPPORT');

        $mode = $request->request->get('action') === 'rollback' ? 'rollback' : 'update';
        try {
            $this->updater->start($mode, $request->request->getBoolean('force_dirty'));
        } catch (\RuntimeException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('admin_system_update');
        }

        $this->addFlash('success', $mode === 'rollback' ? 'Rollback started.' : 'Update started. This page follows its progress.');

        return $this->redirectToRoute('admin_system_update');
    }

    /** Check Update: asks GitHub (git ls-remote over the deploy key) whether there is a newer commit. Read-only; the answer shows on this page. */
    #[Route('/check', name: 'admin_system_update_check', methods: ['POST'])]
    public function check(): Response
    {
        $this->denyAccessUnlessGranted('ROLE_TECH_SUPPORT');

        try {
            $this->updater->check();
        } catch (\RuntimeException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('admin_system_update');
    }

    #[Route('/status', name: 'admin_system_update_status', methods: ['GET'])]
    public function status(): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_TECH_SUPPORT');

        return new JsonResponse([
            'running' => $this->updater->isActive(),
            'status' => $this->updater->status(),
            'current' => $this->updater->currentLabel(),
            'checking' => $this->updater->isChecking(),
            'log' => $this->updater->logTail(),
        ], headers: ['Cache-Control' => 'no-store']);
    }

    /**
     * Generate Key: makes the ed25519 deploy key in pure PHP (no process) and shows its public half for GitHub, repository, Settings, Deploy
     * keys. An existing key is replaced only when the replace box was ticked. The private key is never displayed or logged.
     */
    #[Route('/key', name: 'admin_system_update_generate_key', methods: ['POST'])]
    public function generateKey(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_TECH_SUPPORT');

        $replace = $request->request->get('replace') === '1';
        $existed = $this->deployKey->exists();
        try {
            $public = $this->deployKey->generate($replace, $request->getHost());
        } catch (\RuntimeException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('admin_system_update');
        }

        $fingerprint = DeployKeyGenerator::fingerprint($public);
        $this->auditLogger->log('system', 'SystemUpdate', null, 'system_deploy_key_generated', ($existed ? 'Replaced' : 'Generated') . ' the deploy key (' . $fingerprint . ')');
        $this->addFlash('success', 'A new deploy key was generated. Add the public key below to GitHub, repository, Settings, Deploy keys (read-only).');

        return $this->redirectToRoute('admin_system_update');
    }
}
