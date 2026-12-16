<?php

declare(strict_types=1);

namespace App\Service\Upload;

/**
 * Creates a folder under public/ together with a blank index.html in it (#876), so a web server
 * with directory listings on (Apache without Options -Indexes, nginx autoindex) answers the folder
 * with an empty page instead of listing its files. Every folder the app creates for uploads goes
 * through here; Symfony's File::move() would create the missing folder on its own, without one.
 */
final class BlankIndexDirectory
{
    /** Makes $directory (and any missing parents, each with its own blank index.html) and returns it. */
    public static function ensure(string $directory): string
    {
        $directory = rtrim($directory, '/');

        $missing = [];
        for ($dir = $directory; $dir !== '' && $dir !== '/' && !is_dir($dir); $dir = \dirname($dir)) {
            $missing[] = $dir;
        }
        foreach (array_reverse($missing) as $dir) {
            if (!@mkdir($dir, 0775) && !is_dir($dir)) {
                throw new \RuntimeException(sprintf('Could not create the folder "%s".', $dir));
            }
            self::dropIndex($dir);
        }

        // An existing folder (the first upload after this shipped) gains its index too.
        self::dropIndex($directory);

        return $directory;
    }

    private static function dropIndex(string $dir): void
    {
        $index = $dir . '/index.html';
        if (!is_file($index)) {
            @file_put_contents($index, '');
        }
    }
}
