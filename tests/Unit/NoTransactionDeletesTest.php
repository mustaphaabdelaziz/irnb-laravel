<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** No app code may delete transactions rows (spec 2026-12-16): they are cancelled. */
class NoTransactionDeletesTest extends TestCase
{
    private const PATTERNS = [
        '/Transaction::[^;]*->delete\(\)/s',
        "/table\\(\\s*['\"]transactions['\"]\\s*\\)[^;]*->delete\\(\\)/s",
        '/[tT]ransactions\(\)[^;]*->delete\(\)/s',
    ];

    #[Test]
    public function no_app_file_deletes_transactions(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app'));
        $hits = [];

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            foreach (self::PATTERNS as $pattern) {
                if (preg_match($pattern, $code)) {
                    $hits[] = $file->getPathname();
                }
            }
        }

        $this->assertSame([], $hits);
    }
}
