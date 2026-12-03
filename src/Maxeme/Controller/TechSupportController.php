<?php

declare(strict_types=1);

namespace App\Maxeme\Controller;

use App\Maxeme\Security\Attribute\RequiresPermission;
use App\Maxeme\Settings\PageScriptsSettings;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Tech Support's own screens (the team that runs the software, not the store). */
#[Route('/admin/tech-support', name: 'maxeme_tech_support')]
final class TechSupportController extends AbstractMaxemeController
{
    #[Route('/page-scripts', name: '_page_scripts', methods: ['GET'])]
    #[RequiresPermission('ROLE_TECH_SUPPORT')]
    public function pageScripts(PageScriptsSettings $settings): Response
    {
        return $this->render('maxeme/tech_support/page_scripts.html.twig', ['pageScripts' => $settings->pageScripts()]);
    }

    #[Route('/page-scripts', name: '_page_scripts_save', methods: ['POST'])]
    #[RequiresPermission('ROLE_TECH_SUPPORT')]
    public function savePageScripts(Request $request, PageScriptsSettings $settings): RedirectResponse
    {
        $error = $settings->save((string) $request->request->get('page_scripts', ''));
        $this->addFlash($error === null ? 'success' : 'error', $error ?? 'Page scripts saved.');

        return $this->redirectToRoute('maxeme_tech_support_page_scripts');
    }
}
