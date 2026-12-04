<?php

declare(strict_types=1);

namespace App\Deploy;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The read-only SSH deploy key bin/rbx-install.sh fetches the code with, at <app>/var/.deploy_key (gitignored, mode 600).
 *
 * Generated in PURE PHP with no process at all (no ssh-keygen): libsodium makes the ed25519 pair, and the private half is encoded as an
 * OpenSSH private key (the openssh-key-v1 format: cipher none, kdf none, one key, padded to 8 bytes, matching check ints), which is
 * what `ssh -i` reads. The public half is shown on the System Update page for the owner to paste into GitHub, repository, Settings,
 * Deploy keys (read-only). The private key is never returned to a caller; the public key is derived from the file when it is needed.
 */
final class DeployKeyGenerator
{
    public const KEY_TYPE = 'ssh-ed25519';
    private const MAGIC = "openssh-key-v1\0";
    private const BEGIN = '-----BEGIN OPENSSH PRIVATE KEY-----';
    private const END = '-----END OPENSSH PRIVATE KEY-----';

    private readonly string $dir;

    public function __construct(#[Autowire('%kernel.project_dir%')] string $projectDir)
    {
        $this->dir = rtrim((string) (realpath($projectDir) ?: $projectDir), '/');
    }

    public function path(): string
    {
        return $this->dir . '/var/.deploy_key';
    }

    public function exists(): bool
    {
        return is_file($this->path());
    }

    /**
     * Makes a new key pair and writes the private key atomically with mode 0600. An existing key is only replaced when $replace is true.
     *
     * @return string the public key line, `ssh-ed25519 AAAA... maxemeauto-deploy@<host>`
     *
     * @throws \RuntimeException when a key exists and $replace is false, or the file cannot be written
     */
    public function generate(bool $replace = false, ?string $host = null): string
    {
        if ($this->exists() && !$replace) {
            throw new \RuntimeException('A deploy key already exists. Confirm that it may be replaced.');
        }
        if (!\function_exists('sodium_crypto_sign_keypair')) {
            throw new \RuntimeException('The PHP sodium extension is required to generate a key.');
        }
        $host = $host ?? (gethostname() ?: 'server');
        $comment = 'maxemeauto-deploy@' . preg_replace('/[^A-Za-z0-9.-]/', '-', $host);

        $pair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($pair);
        $secret = sodium_crypto_sign_secretkey($pair);   // 64 bytes: the 32-byte seed followed by the public key
        $pem = self::encodePrivateKey($public, $secret, $comment);
        sodium_memzero($pair);

        $this->writeAtomically($pem);

        return self::publicLine($public, $comment);
    }

    /** The public key line of the key on disk, derived from the private key file; null when there is none or it cannot be read. */
    public function publicKey(): ?string
    {
        $pem = @file_get_contents($this->path());
        if ($pem === false) {
            return null;
        }
        try {
            $key = self::decodePrivateKey($pem);
        } catch (\RuntimeException) {
            return null;
        }

        return self::publicLine($key['public'], $key['comment']);
    }

    /** True when group or others can read the file (the installer refuses such a key). */
    public function isTooOpen(): bool
    {
        clearstatcache(true, $this->path());
        $perms = @fileperms($this->path());

        return $perms !== false && ($perms & 0077) !== 0;
    }

    /** The SHA256 fingerprint GitHub shows for the key, from its public key line. */
    public static function fingerprint(string $publicLine): string
    {
        $blob = base64_decode(explode(' ', $publicLine)[1] ?? '', true) ?: '';

        return 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    public static function publicLine(string $public, string $comment): string
    {
        return self::KEY_TYPE . ' ' . base64_encode(self::string(self::KEY_TYPE) . self::string($public)) . ($comment !== '' ? ' ' . $comment : '');
    }

    /** @internal exposed for tests: the openssh-key-v1 encoding of an ed25519 pair. */
    public static function encodePrivateKey(string $public, string $secret, string $comment): string
    {
        $check = random_bytes(4);   // the two check ints must match, or a reader knows the key was decrypted wrongly
        $section = $check . $check
            . self::string(self::KEY_TYPE) . self::string($public) . self::string($secret) . self::string($comment);
        for ($pad = 1; \strlen($section) % 8 !== 0; ++$pad) {
            $section .= \chr($pad);   // block size 8 for the "none" cipher; padding is 1, 2, 3, ...
        }
        $blob = self::MAGIC
            . self::string('none') . self::string('none') . self::string('')   // cipher, kdf, kdf options
            . pack('N', 1)                                                       // one key
            . self::string(self::string(self::KEY_TYPE) . self::string($public))
            . self::string($section);

        return self::BEGIN . "\n" . chunk_split(base64_encode($blob), 70, "\n") . self::END . "\n";
    }

    /**
     * @internal exposed for tests and publicKey()
     *
     * @return array{public: string, secret: string, comment: string}
     *
     * @throws \RuntimeException when this is not an unencrypted ed25519 openssh-key-v1 file
     */
    public static function decodePrivateKey(string $pem): array
    {
        if (preg_match('/-----BEGIN OPENSSH PRIVATE KEY-----(.+?)-----END OPENSSH PRIVATE KEY-----/s', $pem, $m) !== 1) {
            throw new \RuntimeException('Not an OpenSSH private key.');
        }
        $blob = base64_decode((string) preg_replace('/\s+/', '', $m[1]), true);
        if ($blob === false || !str_starts_with($blob, self::MAGIC)) {
            throw new \RuntimeException('Not an openssh-key-v1 key.');
        }
        $offset = \strlen(self::MAGIC);
        $cipher = self::read($blob, $offset);
        $kdf = self::read($blob, $offset);
        self::read($blob, $offset);   // kdf options
        if ($cipher !== 'none' || $kdf !== 'none') {
            throw new \RuntimeException('The key is encrypted.');
        }
        if (self::readInt($blob, $offset) !== 1) {
            throw new \RuntimeException('Expected exactly one key.');
        }
        self::read($blob, $offset);   // the public key blob (repeated inside the private section)
        $section = self::read($blob, $offset);
        if (\strlen($section) % 8 !== 0) {
            throw new \RuntimeException('The private section is not padded to 8 bytes.');
        }
        $at = 0;
        if (self::readInt($section, $at) !== self::readInt($section, $at)) {
            throw new \RuntimeException('The check ints do not match.');
        }
        if (self::read($section, $at) !== self::KEY_TYPE) {
            throw new \RuntimeException('Not an ed25519 key.');
        }
        $public = self::read($section, $at);
        $secret = self::read($section, $at);
        $comment = self::read($section, $at);
        if (\strlen($public) !== 32 || \strlen($secret) !== 64 || !hash_equals($public, substr($secret, 32))) {
            throw new \RuntimeException('The key material is malformed.');
        }
        $expected = '';
        for ($pad = 1; $at + \strlen($expected) < \strlen($section); ++$pad) {
            $expected .= \chr($pad);
        }
        if (substr($section, $at) !== $expected) {
            throw new \RuntimeException('The padding is malformed.');
        }

        return ['public' => $public, 'secret' => $secret, 'comment' => $comment];
    }

    private static function string(string $value): string
    {
        return pack('N', \strlen($value)) . $value;
    }

    private static function readInt(string $data, int &$offset): int
    {
        if ($offset + 4 > \strlen($data)) {
            throw new \RuntimeException('The key is truncated.');
        }
        $value = unpack('N', substr($data, $offset, 4));
        $offset += 4;

        return (int) $value[1];
    }

    private static function read(string $data, int &$offset): string
    {
        $length = self::readInt($data, $offset);
        if ($offset + $length > \strlen($data)) {
            throw new \RuntimeException('The key is truncated.');
        }
        $value = substr($data, $offset, $length);
        $offset += $length;

        return $value;
    }

    /** A temporary file next to the key, created private (umask 0177, then chmod 0600) BEFORE any key material is written, then renamed over it. */
    private function writeAtomically(string $pem): void
    {
        $varDir = $this->dir . '/var';
        if (!is_dir($varDir) && !@mkdir($varDir, 0775, true) && !is_dir($varDir)) {
            throw new \RuntimeException('Could not create ' . $varDir . '.');
        }
        $tmp = $varDir . '/.deploy_key.' . bin2hex(random_bytes(6)) . '.tmp';
        $old = umask(0177);
        try {
            $handle = @fopen($tmp, 'xb');
        } finally {
            umask($old);
        }
        if ($handle === false) {
            throw new \RuntimeException('Could not write the deploy key in ' . $varDir . '.');
        }
        try {
            if (!chmod($tmp, 0600) || fwrite($handle, $pem) !== \strlen($pem) || !fflush($handle)) {
                throw new \RuntimeException('Could not write the deploy key.');
            }
            fclose($handle);
            if (!rename($tmp, $this->path())) {
                throw new \RuntimeException('Could not put the deploy key in place.');
            }
        } catch (\Throwable $e) {
            if (\is_resource($handle)) {
                fclose($handle);
            }
            @unlink($tmp);

            throw $e;
        }
    }
}
