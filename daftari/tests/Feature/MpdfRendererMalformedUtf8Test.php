<?php

namespace Tests\Feature;

use App\Services\MpdfRenderer;
use Tests\TestCase;

/**
 * "PDF generation failed" on the Year-End Audit Pack — preg_replace()
 * with the /u modifier silently returns null for the WHOLE subject string
 * on even one malformed UTF-8 byte anywhere in it (a name/memo/address
 * saved under a different encoding at some point), which then crashed
 * mPDF's WriteHTML() outright. See MpdfRenderer::stripArabicDiacritics()'s
 * own docblock for the full reasoning.
 */
class MpdfRendererMalformedUtf8Test extends TestCase
{
    private function stripArabicDiacritics(string $html): string
    {
        $method = new \ReflectionMethod(MpdfRenderer::class, 'stripArabicDiacritics');
        $method->setAccessible(true);

        return $method->invoke(new MpdfRenderer, $html);
    }

    public function test_malformed_utf8_bytes_no_longer_turn_the_whole_document_into_null(): void
    {
        $withBadByte = 'Invoice for '."\xC3".' Construction Co.';

        $this->assertFalse(mb_check_encoding($withBadByte, 'UTF-8'), 'Precondition: this string really is malformed UTF-8.');

        $result = $this->stripArabicDiacritics($withBadByte);

        $this->assertIsString($result);
        $this->assertNotSame('', $result);
        $this->assertStringContainsString('Invoice for', $result);
        $this->assertStringContainsString('Construction Co.', $result);
    }

    public function test_well_formed_arabic_diacritics_are_still_stripped_as_before(): void
    {
        // A tanween fatha (ً, U+064B) on a perfectly valid UTF-8 string —
        // the ordinary case this method exists for must keep working
        // exactly as before.
        $withDiacritic = "\u{0645}\u{0631}\u{062D}\u{0628}\u{064B}";

        $result = $this->stripArabicDiacritics($withDiacritic);

        $this->assertStringNotContainsString("\u{064B}", $result);
    }

    public function test_a_document_containing_a_malformed_byte_still_renders_instead_of_throwing(): void
    {
        $dir = sys_get_temp_dir().'/mpdf-malformed-utf8-test';
        @mkdir($dir);
        file_put_contents($dir.'/mpdf-malformed-utf8-test-view.blade.php', '<p>{!! $raw !!}</p>');
        \Illuminate\Support\Facades\View::addLocation($dir);

        $html = app(MpdfRenderer::class)->render('mpdf-malformed-utf8-test-view', ['raw' => 'Client: '."\xC3".' Trading Est.']);

        $this->assertStringStartsWith('%PDF', $html);
    }
}
