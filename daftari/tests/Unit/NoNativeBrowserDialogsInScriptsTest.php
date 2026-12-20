<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Companion to NoNativeBrowserDialogsTest: the JavaScript sources must not
 * open the browser's native prompt/confirm boxes either. (app-dialog.js
 * itself is exempt — it is the thing that replaces them.)
 */
class NoNativeBrowserDialogsInScriptsTest extends TestCase
{
    public function test_no_script_opens_a_native_prompt_or_confirm(): void
    {
        $offenders = [];
        $dir = dirname(__DIR__, 2).'/resources/js';

        foreach (glob($dir.'/*.js') as $file) {
            if (basename($file) === 'app-dialog.js') {
                continue;
            }
            if (preg_match('/(?<![\w.])(?:window\.)?(?:confirm|prompt)\s*\(/', file_get_contents($file))) {
                $offenders[] = basename($file);
            }
        }

        $this->assertSame([], $offenders, 'Use window.appDialog.confirm()/prompt() instead.');
    }
}
