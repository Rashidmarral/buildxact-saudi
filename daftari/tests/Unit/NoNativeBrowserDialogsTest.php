<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Confirmations go through the in-app dialog (resources/js/app-dialog.js,
 * declared with data-confirm / data-prompt-field), never the browser's native
 * confirm()/prompt() — those look unprofessional and, when the message holds
 * an apostrophe, silently break the inline handler so the action runs unasked.
 */
class NoNativeBrowserDialogsTest extends TestCase
{
    public function test_no_view_uses_a_native_confirm_or_prompt(): void
    {
        $offenders = [];
        $root = dirname(__DIR__, 2).'/resources/views';

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            if (preg_match('/(?<![\w.])(?:window\.)?(?:confirm|prompt)\s*\(/', file_get_contents($file->getPathname()))) {
                $offenders[] = str_replace($root.'/', '', $file->getPathname());
            }
        }

        $this->assertSame([], $offenders, 'Use data-confirm (and data-prompt-field) instead of confirm()/prompt().');
    }
}
