<?php

declare(strict_types=1);

namespace App\Tests\Asset;

use App\Service\Upload\BlankIndexDirectory;
use PHPUnit\Framework\TestCase;

/**
 * #876: /uploads/ and /assets/ answered with a directory listing. A blank index.html in EVERY folder
 * under public/ stops that on any web server (Apache without Options -Indexes, nginx autoindex).
 */
final class PublicFoldersHaveABlankIndexTest extends TestCase
{
    private const PUBLIC_DIR = __DIR__ . '/../../public';

    public function testEveryFolderUnderPublicHasABlankIndex(): void
    {
        $missing = [];
        $folders = 0;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::PUBLIC_DIR, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $entry) {
            // A symlink (the dev server's /mockup/ checkout) is not this repo's folder.
            if (!$entry->isDir() || $entry->isLink()) {
                continue;
            }
            ++$folders;
            $index = $entry->getPathname() . '/index.html';
            if (!is_file($index)) {
                $missing[] = substr($entry->getPathname(), strlen(self::PUBLIC_DIR));
            } elseif (filesize($index) !== 0) {
                $missing[] = substr($entry->getPathname(), strlen(self::PUBLIC_DIR)) . ' (index.html is not blank)';
            }
        }

        self::assertGreaterThan(3, $folders);
        self::assertSame([], $missing, 'Folders under public/ without a blank index.html');
    }

    public function testThePublicRootIsServedByTheFrontController(): void
    {
        // The root is the one folder without an index.html: index.php answers it, so it never lists.
        self::assertFileExists(self::PUBLIC_DIR . '/index.php');
    }

    public function testEveryFolderTheAppCreatesUnderPublicGetsABlankIndex(): void
    {
        $root = sys_get_temp_dir() . '/blank-index-' . bin2hex(random_bytes(4));
        mkdir($root);
        try {
            $dir = BlankIndexDirectory::ensure($root . '/uploads/branding/deeper');

            self::assertSame($root . '/uploads/branding/deeper', $dir);
            foreach (['uploads', 'uploads/branding', 'uploads/branding/deeper'] as $created) {
                self::assertFileExists($root . '/' . $created . '/index.html', $created);
                self::assertSame(0, filesize($root . '/' . $created . '/index.html'));
            }

            // An existing folder (and a second call) is left alone apart from gaining its index.
            file_put_contents($root . '/old.txt', 'x');
            BlankIndexDirectory::ensure($root);
            self::assertFileExists($root . '/index.html');
            self::assertSame('x', file_get_contents($root . '/old.txt'));
        } finally {
            self::removeTree($root);
        }
    }

    /** Guard against a new upload path that creates folders under public/ by itself (File::move() does). */
    public function testEveryUploadToAPublicFolderGoesThroughTheHelper(): void
    {
        $offenders = [];
        $roots = [__DIR__ . '/../../src', ...glob(__DIR__ . '/../../modules/*/src', \GLOB_ONLYDIR)];
        foreach ($roots as $root) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() !== 'php' || $file->getFilename() === 'BlankIndexDirectory.php') {
                    continue;
                }
                $code = (string) file_get_contents($file->getPathname());
                if (str_contains($code, "/public/uploads/") && !str_contains($code, 'BlankIndexDirectory')) {
                    $offenders[] = substr($file->getPathname(), strlen(dirname(__DIR__, 2)));
                }
            }
        }

        self::assertSame([], $offenders, 'These write under public/uploads without BlankIndexDirectory::ensure()');
    }

    private static function removeTree(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($dir);
    }
}
