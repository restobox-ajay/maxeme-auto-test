<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Support;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Runs a Maxeme controller action directly, with a session for its flashes, as the kernel would after
 * routing, security and CSRF have passed (those have their own tests). Use inside a KernelTestCase.
 */
trait CallsControllers
{
    private function requestWithSession(string $method, string $uri, array $post = [], array $query = []): Request
    {
        $request = Request::create($uri, $method, $query + [], [], [], [], null);
        $request->request->replace($post);
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get(RequestStack::class)->push($request);

        return $request;
    }

    /** @return list<string> the flash messages of $type the request collected */
    private function flashes(Request $request, string $type): array
    {
        return $request->getSession()->getFlashBag()->peek($type);
    }
}
