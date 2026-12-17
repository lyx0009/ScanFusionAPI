<?php

namespace App\Services;

use Smalot\PdfParser\Parser;
use Throwable;

class PdfTextExtractor
{
    /**
     * Extract raw text from a PDF file path or binary string.
     */
    public function extractFromContent(string $pdfContent): ?string
    {
        if (trim($pdfContent) === '') {
            return null;
        }

        try {
            $parser = new Parser;
            $document = $parser->parseContent($pdfContent);
            $text = $document->getText();
        } catch (Throwable) {
            return null;
        }

        $text = trim((string) $text);

        return $text === '' ? null : $text;
    }

    public function extractFromFile(string $path): ?string
    {
        if (! is_file($path)) {
            return null;
        }

        try {
            $parser = new Parser;
            $document = $parser->parseFile($path);
            $text = $document->getText();
        } catch (Throwable) {
            return null;
        }

        $text = trim((string) $text);

        return $text === '' ? null : $text;
    }
}
