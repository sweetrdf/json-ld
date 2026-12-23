<?php

declare(strict_types=1);

/*
 * (c) Markus Lanthaler <mail@markus-lanthaler.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ML\JsonLD\Test;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Loads every class of src/ in a fresh PHP process with all diagnostics enabled
 *
 * Diagnostics raised while a file is compiled (e.g. PHP 8.5 deprecates
 * reading $http_response_header) are not attributed to a test by PHPUnit
 * if the class was loaded outside of a test, e.g. in setUpBeforeClass(),
 * so they would go unnoticed otherwise.
 */
class SourceFilesLoadCleanlyTest extends TestCase
{
    public function testAllClassesLoadWithoutDiagnostics(): void
    {
        $root = dirname(__DIR__);
        $script = <<<'PHP'
            require $argv[1] . '/vendor/autoload.php';
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argv[1] . '/src', FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ('php' !== $file->getExtension()) {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($argv[1] . '/src/'), -4);
                $class = 'ML\\JsonLD\\' . str_replace(DIRECTORY_SEPARATOR, '\\', $relative);
                if (!class_exists($class) && !interface_exists($class) && !trait_exists($class)) {
                    echo "Not loadable: $class\n";
                }
            }
            PHP;

        $process = new Process(array(
            PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', '-r', $script, $root,
        ));
        $process->mustRun();

        $this->assertSame('', $process->getErrorOutput() . $process->getOutput());
    }
}
