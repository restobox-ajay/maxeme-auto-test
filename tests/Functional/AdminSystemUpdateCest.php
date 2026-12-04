<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Entity\AdminUser;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Tests\Support\FunctionalTester;

/**
 * /admin/system/update: Tech Support only, CSRF on every POST, and Generate Key writes a private (0600) OpenSSH key and shows only the
 * public half. The page's Update Now / Check Update / Roll back buttons are NOT submitted here with a valid token on purpose: that would
 * start the real bin/rbx-install.sh of this checkout. (SystemUpdaterTest launches a fake script instead.)
 *
 * The key lives at <project>/var/.deploy_key, which is the real one on a developer machine, so any existing key is set aside first
 * and put back afterwards.
 */
final class AdminSystemUpdateCest
{
    private string $keyPath;
    private ?string $savedKey = null;

    public function _before(FunctionalTester $I): void
    {
        $this->keyPath = \dirname(__DIR__, 2) . '/var/.deploy_key';
        $this->savedKey = is_file($this->keyPath) ? (string) file_get_contents($this->keyPath) : null;
        @unlink($this->keyPath);
        $I->grabService('cache.rate_limiter')->clear();
    }

    public function _after(FunctionalTester $I): void
    {
        @unlink($this->keyPath);
        if ($this->savedKey !== null) {
            file_put_contents($this->keyPath, $this->savedKey);
            chmod($this->keyPath, 0600);
        }
    }

    private function admin(FunctionalTester $I, string $email, array $roles): AdminUser
    {
        $hasher = $I->grabService(UserPasswordHasherInterface::class);
        $user = (new AdminUser())->setEmail($email);
        $user->setRoles($roles);
        $user->setPassword($hasher->hashPassword($user, 'test-password-123'));
        $I->haveInRepository($user);

        return $user;
    }

    private function actAs(FunctionalTester $I, array $roles, string $email): void
    {
        $I->amLoggedInAs($this->admin($I, $email, $roles), 'admin');
        $I->haveHttpHeader('Host', 'admin.localhost');
    }

    private function token(FunctionalTester $I): string
    {
        $I->amOnPage('/admin/system/update');

        return (string) $I->grabAttributeFrom('input[name="_token"]', 'value');
    }

    private function auditCount(FunctionalTester $I, string $action): int
    {
        return (int) $I->grabService(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM audit_log WHERE action = ?', [$action]);
    }

    // ---- who may reach it ------------------------------------------------------------------

    public function techSupportSeesThePage(FunctionalTester $I): void
    {
        $this->actAs($I, ['ROLE_TECH_SUPPORT'], 'su-ts@example.test');

        $I->amOnPage('/admin/system/update');
        $I->seeResponseCodeIsSuccessful();
        $I->see('System Update');
        $I->see('Installed:');
        $I->see('Last update:');
        $I->see('Generate Key');
        $I->seeElement('#primary-navigation a[href$="/admin/system/update"]');
    }

    public function aSuperAdminCannotReachItAndDoesNotSeeTheMenuEntry(FunctionalTester $I): void
    {
        $this->actAs($I, ['ROLE_SUPER_ADMIN'], 'su-super@example.test');

        $I->amOnPage('/admin/db');
        $I->seeResponseCodeIsSuccessful();
        $I->dontSeeElement('#primary-navigation a[href$="/admin/system/update"]');

        $I->amOnPage('/admin/system/update');
        $I->seeResponseCodeIs(403);
        $I->amOnPage('/admin/system/update/status');
        $I->seeResponseCodeIs(403);
    }

    public function aPlainAdminCannotReachItAtAll(FunctionalTester $I): void
    {
        $this->actAs($I, ['ROLE_ADMIN'], 'su-admin@example.test');

        $I->amOnPage('/admin/system/update');
        $I->seeResponseCodeIs(403);
    }

    public function noOneBelowTechSupportCanPostAnythingEvenWithAValidToken(FunctionalTester $I): void
    {
        $this->actAs($I, ['ROLE_SUPER_ADMIN'], 'su-super-post@example.test');
        $I->amOnPage('/admin/db');
        $token = (string) $I->grabAttributeFrom('input[name="_token"]', 'value');

        foreach (['/admin/system/update/key', '/admin/system/update/start', '/admin/system/update/check'] as $url) {
            $I->sendAjaxPostRequest($url, ['_token' => $token, 'action' => 'update']);
            $I->seeResponseCodeIs(403);
        }
        $I->assertFileDoesNotExist($this->keyPath, 'a Super Admin cannot generate the deploy key');
        $I->assertSame(0, $this->auditCount($I, 'system_update_start'));
    }

    // ---- CSRF ------------------------------------------------------------------------------

    public function everyPostNeedsTheCsrfToken(FunctionalTester $I): void
    {
        $this->actAs($I, ['ROLE_TECH_SUPPORT'], 'su-csrf@example.test');
        $I->amOnPage('/admin/system/update');

        foreach (['/admin/system/update/key', '/admin/system/update/start', '/admin/system/update/check'] as $url) {
            $I->sendAjaxPostRequest($url, ['_token' => 'not-a-real-token', 'action' => 'update']);
            $I->seeResponseCodeIs(403);
        }
        $I->sendAjaxPostRequest('/admin/system/update/key', []);
        $I->seeResponseCodeIs(403);

        $I->assertFileDoesNotExist($this->keyPath, 'no token, no key');
        $I->assertSame(0, $this->auditCount($I, 'system_deploy_key_generated'));
        $I->assertSame(0, $this->auditCount($I, 'system_update_start'));
    }

    // ---- Generate Key ----------------------------------------------------------------------

    public function generateKeyWritesAPrivateKeyShowsOnlyThePublicOneAndAuditsIt(FunctionalTester $I): void
    {
        $this->actAs($I, ['ROLE_TECH_SUPPORT'], 'su-key@example.test');
        $I->amOnPage('/admin/system/update');
        $I->see('No deploy key yet');
        $token = (string) $I->grabAttributeFrom('input[name="_token"]', 'value');

        $I->sendAjaxPostRequest('/admin/system/update/key', ['_token' => $token]);
        $I->seeResponseCodeIsSuccessful();

        $I->assertFileExists($this->keyPath);
        clearstatcache();
        $I->assertSame(0600, fileperms($this->keyPath) & 0777, 'the private key is mode 0600');
        $pem = (string) file_get_contents($this->keyPath);
        $I->assertStringStartsWith('-----BEGIN OPENSSH PRIVATE KEY-----', $pem);

        $I->see('A new deploy key was generated');   // the flash, on the page the POST redirected to
        $I->seeElement('textarea.deploy-public-key');
        $public = trim($I->grabTextFrom('textarea.deploy-public-key'));
        $I->assertMatchesRegularExpression('/^ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAA\S+ maxemeauto-deploy@\S+$/', $public);
        $I->dontSee('BEGIN OPENSSH PRIVATE KEY');
        $I->assertStringNotContainsString(substr(trim(explode("\n", $pem)[1]), 0, 40), (string) $I->grabPageSource(), 'no part of the private key is on the page');

        $I->assertSame(1, $this->auditCount($I, 'system_deploy_key_generated'));
        $summary = (string) $I->grabService(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT summary FROM audit_log WHERE action = ?', ['system_deploy_key_generated']);
        $I->assertStringContainsString('SHA256:', $summary);
        $I->assertStringNotContainsString('PRIVATE', $summary);
    }

    public function replacingAnExistingKeyNeedsTheConfirmationFlag(FunctionalTester $I): void
    {
        $this->actAs($I, ['ROLE_TECH_SUPPORT'], 'su-replace@example.test');
        $token = $this->token($I);
        $I->sendAjaxPostRequest('/admin/system/update/key', ['_token' => $token]);
        $first = (string) file_get_contents($this->keyPath);

        $token = $this->token($I);
        $I->seeElement('input[type="checkbox"][name="replace"]');
        $I->sendAjaxPostRequest('/admin/system/update/key', ['_token' => $token]);
        $I->assertSame($first, (string) file_get_contents($this->keyPath), 'without the replace flag the key is untouched');
        $I->see('already exists');   // the refusal, on the page the POST redirected to

        $token = $this->token($I);
        $I->sendAjaxPostRequest('/admin/system/update/key', ['_token' => $token, 'replace' => '1']);
        $I->assertNotSame($first, (string) file_get_contents($this->keyPath), 'with it, the key is replaced');
        clearstatcache();
        $I->assertSame(0600, fileperms($this->keyPath) & 0777);
        $I->assertSame(2, $this->auditCount($I, 'system_deploy_key_generated'));
    }

    // ---- polling ---------------------------------------------------------------------------

    public function theStatusEndpointIsJsonForTechSupport(FunctionalTester $I): void
    {
        $this->actAs($I, ['ROLE_TECH_SUPPORT'], 'su-status@example.test');

        $I->amOnPage('/admin/system/update/status');
        $I->seeResponseCodeIsSuccessful();
        $data = json_decode($I->grabPageSource(), true);
        $I->assertIsArray($data);
        $I->assertArrayHasKey('running', $data);
        $I->assertArrayHasKey('log', $data);
        $I->assertArrayHasKey('current', $data);
        $I->assertArrayHasKey('checking', $data);
    }
}
