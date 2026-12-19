<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/** Packs already-rendered PDFs into one ZIP download. */
class PdfZip
{
    public const MAX_FILES = 50;

    /** @param array<string,string> $files file name => PDF bytes */
    public static function download(string $zipName, array $files): Response
    {
        $path = tempnam(sys_get_temp_dir(), 'pdfzip');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);

        foreach ($files as $name => $bytes) {
            $safe = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?: 'document';
            $zip->addFromString($safe, $bytes);
        }

        $zip->close();
        $content = file_get_contents($path);
        @unlink($path);

        return response($content, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="'.$zipName.'"',
        ]);
    }
}
