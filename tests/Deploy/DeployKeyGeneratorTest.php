<?php

declare(strict_types=1);

namespace App\Tests\Deploy;

use App\Deploy\DeployKeyGenerator;
use PHPUnit\Framework\TestCase;

final class DeployKeyGeneratorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/deploykey-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/var', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function generator(): DeployKeyGenerator
    {
        return new DeployKeyGenerator($this->root);
    }

    public function testItWritesAnOpenSshPrivateKeyWithMode0600AndReturnsThePublicLine(): void
    {
        $public = $this->generator()->generate(host: 'shop.example.com');

        $path = $this->root . '/var/.deploy_key';
        self::assertFileExists($path);
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertSame([], glob($this->root . '/var/.deploy_key.*') ?: [], 'no temporary file is left behind');
        $pem = (string) file_get_contents($path);
        self::assertStringStartsWith("-----BEGIN OPENSSH PRIVATE KEY-----\n", $pem);
        self::assertStringEndsWith("-----END OPENSSH PRIVATE KEY-----\n", $pem);
        self::assertMatchesRegularExpression('/^ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAA[A-Za-z0-9+\/]+ maxemeauto-deploy@shop\.example\.com$/', $public);
        self::assertStringNotContainsString(base64_encode(substr(DeployKeyGenerator::decodePrivateKey($pem)['secret'], 0, 32)), $public, 'the public line holds no private material');
    }

    /** The private key is decoded here, field by field, and what comes out must be a working ed25519 pair. */
    public function testThePrivateKeyDecodesAndItsPublicKeyMatchesAndSigns(): void
    {
        $public = $this->generator()->generate(host: 'h');
        $pem = (string) file_get_contents($this->root . '/var/.deploy_key');

        $blob = base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem), true);
        self::assertIsString($blob);
        self::assertStringStartsWith("openssh-key-v1\0", $blob);
        $key = DeployKeyGenerator::decodePrivateKey($pem);

        // cipher none, kdf none, one key, and a private section padded to 8 bytes with 1, 2, 3...
        self::assertSame("\0\0\0\4none\0\0\0\4none\0\0\0\0\0\0\0\1", substr($blob, 15, 24));

        self::assertSame(32, \strlen($key['public']));
        self::assertSame(64, \strlen($key['secret']));
        self::assertSame($key['public'], substr($key['secret'], 32), 'the private key carries its own public half');
        self::assertSame($public, DeployKeyGenerator::publicLine($key['public'], $key['comment']));
        self::assertSame($public, $this->generator()->publicKey(), 'the page derives the public key from the file');

        $message = 'the deploy key signs and verifies';
        $signature = sodium_crypto_sign_detached($message, $key['secret']);
        self::assertTrue(sodium_crypto_sign_verify_detached($signature, $message, $key['public']));
        self::assertFalse(sodium_crypto_sign_verify_detached($signature, $message . '!', $key['public']));
    }

    public function testTheCheckIntsMatchAndThePaddingIsCounting(): void
    {
        $this->generator()->generate();
        $pem = (string) file_get_contents($this->root . '/var/.deploy_key');
        $blob = (string) base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem), true);

        // Walk to the private section: magic, three strings, the key count, the public blob, then the section.
        $at = \strlen("openssh-key-v1\0");
        foreach ([1, 2, 3] as $ignored) {
            $at += 4 + (int) unpack('N', substr($blob, $at, 4))[1];
        }
        $at += 4;
        $at += 4 + (int) unpack('N', substr($blob, $at, 4))[1];
        $length = (int) unpack('N', substr($blob, $at, 4))[1];
        $section = substr($blob, $at + 4, $length);

        self::assertSame(0, $length % 8, 'padded to the 8 byte block size of the none cipher');
        self::assertSame(substr($section, 0, 4), substr($section, 4, 4), 'both check ints are the same');
        $last = \ord($section[\strlen($section) - 1]);
        self::assertLessThanOrEqual(7, $last);
        self::assertSame(implode('', array_map('chr', range(1, $last))), substr($section, -$last), 'padding is 1, 2, 3, ...');
    }

    public function testAnExistingKeyIsOnlyReplacedWhenConfirmed(): void
    {
        $first = $this->generator()->generate(host: 'h');
        $before = (string) file_get_contents($this->root . '/var/.deploy_key');

        try {
            $this->generator()->generate(host: 'h');
            self::fail('an existing key was replaced without confirmation');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('replaced', $e->getMessage());
        }
        self::assertSame($before, (string) file_get_contents($this->root . '/var/.deploy_key'));

        $second = $this->generator()->generate(true, 'h');
        self::assertNotSame($first, $second);
        self::assertNotSame($before, (string) file_get_contents($this->root . '/var/.deploy_key'));
        self::assertSame(0600, fileperms($this->root . '/var/.deploy_key') & 0777);
    }

    public function testNoKeyMeansNoPublicKeyAndAGarbledKeyIsNotMistakenForOne(): void
    {
        self::assertFalse($this->generator()->exists());
        self::assertNull($this->generator()->publicKey());

        file_put_contents($this->root . '/var/.deploy_key', "-----BEGIN OPENSSH PRIVATE KEY-----\nAAAA\n-----END OPENSSH PRIVATE KEY-----\n");
        self::assertTrue($this->generator()->exists());
        self::assertNull($this->generator()->publicKey());
    }

    public function testAKeyReadableByOthersIsReported(): void
    {
        $this->generator()->generate();
        self::assertFalse($this->generator()->isTooOpen());
        chmod($this->root . '/var/.deploy_key', 0640);
        self::assertTrue($this->generator()->isTooOpen());
    }

    public function testTheFingerprintIsTheSha256GithubShows(): void
    {
        $public = $this->generator()->generate();
        $blob = (string) base64_decode(explode(' ', $public)[1], true);

        self::assertSame('SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '='), DeployKeyGenerator::fingerprint($public));
    }

    /** The real reader: OpenSSH itself must accept the file and derive the same public key from it. */
    public function testSshKeygenReadsItAndDerivesTheSamePublicKey(): void
    {
        $sshKeygen = trim((string) shell_exec('command -v ssh-keygen 2>/dev/null'));
        if ($sshKeygen === '') {
            self::markTestSkipped('ssh-keygen is not installed here, so OpenSSH itself was NOT asked to read the generated key.');
        }
        $public = $this->generator()->generate(host: 'h');

        $derived = trim((string) shell_exec(escapeshellarg($sshKeygen) . ' -y -P "" -f ' . escapeshellarg($this->root . '/var/.deploy_key') . ' </dev/null 2>&1'));

        self::assertSame(explode(' ', $public)[0] . ' ' . explode(' ', $public)[1], explode(' ', $derived)[0] . ' ' . explode(' ', $derived)[1], $derived);
    }
}
