<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Every user-facing string passed to __() must have an Arabic entry in
 * lang/ar.json, otherwise Arabic users see English. Platform-admin and partner
 * screens are English-only by design and are skipped.
 *
 * When this fails, add the listed strings to lang/ar.json.
 */
class ArabicTranslationCoverageTest extends TestCase
{
    public function test_every_user_facing_string_has_an_arabic_translation(): void
    {
        $arabic = json_decode(File::get(base_path('lang/ar.json')), true, 512, JSON_THROW_ON_ERROR);
        $missing = [];

        foreach ([resource_path('views'), app_path()] as $root) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $path = str_replace('\\', '/', $file->getPathname());
                $lower = strtolower($path);
                if (str_contains($lower, '/admin') || str_contains($lower, '/partner')) {
                    continue;
                }

                preg_match_all('/__\(\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)")/', File::get($path), $matches, PREG_SET_ORDER);
                foreach ($matches as $m) {
                    $key = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
                    $key = str_replace(["\\'", '\\"'], ["'", '"'], $key);
                    if ($key === '' || str_contains($key, "\n") || preg_match('/^[a-z_]+(\.[a-z_]+)+$/', $key)) {
                        continue;
                    }
                    if (! array_key_exists($key, $arabic)) {
                        $missing[$key] = str_replace(base_path().'/', '', $path);
                    }
                }
            }
        }

        $this->assertSame([], array_slice($missing, 0, 20, true), count($missing).' user-facing string(s) have no Arabic entry in lang/ar.json (first 20 shown).');
    }

    public function test_arabic_entries_keep_the_same_placeholders_as_the_english_key(): void
    {
        $arabic = json_decode(File::get(base_path('lang/ar.json')), true, 512, JSON_THROW_ON_ERROR);
        $bad = [];
        foreach ($arabic as $key => $value) {
            if (! is_string($value)) {
                continue;
            }
            preg_match_all('/:[a-zA-Z_]+/', $key, $a);
            preg_match_all('/:[a-zA-Z_]+/', $value, $b);
            $x = $a[0];
            $y = $b[0];
            sort($x);
            sort($y);
            // Only flag a placeholder the Arabic text lost or invented.
            if ($x !== $y && array_diff($x, $y) !== []) {
                $bad[$key] = $value;
            }
        }

        $this->assertSame([], array_slice($bad, 0, 10, true), 'Arabic text dropped a :placeholder from its English key.');
    }
}
