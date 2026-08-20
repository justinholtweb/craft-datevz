<?php

namespace justinholtweb\datevz\format;

/**
 * The DATEV flavour of CSV.
 *
 * Semicolon separated, CRLF terminated, text quoted and numbers bare, and — by default —
 * Windows-1252 encoded, because that is what the DATEV import expects. A UTF-8 file with a BOM is
 * accepted by current releases and is the better choice when the shop has customers whose names
 * do not survive the trip to CP1252; both are offered and neither is guessed.
 */
abstract class Csv
{
    public const DELIMITER = ';';
    public const EOL = "\r\n";

    public const ENCODING_CP1252 = 'cp1252';
    public const ENCODING_UTF8_BOM = 'utf8-bom';

    public const UTF8_BOM = "\xEF\xBB\xBF";

    /**
     * One line of cells. A cell is `['value' => string, 'quote' => bool]`.
     *
     * An empty text cell is written as nothing rather than `""`: DATEV's own exports do, and an
     * empty pair of quotes in a numeric-adjacent column has been known to trip older importers.
     *
     * @param array<int, array{value: string, quote: bool}> $cells
     */
    public static function line(array $cells): string
    {
        $out = [];

        foreach ($cells as $cell) {
            $value = (string)($cell['value'] ?? '');
            $quote = (bool)($cell['quote'] ?? false);

            if ($quote && $value !== '') {
                $value = '"' . str_replace('"', '""', $value) . '"';
            }

            $out[] = $value;
        }

        return implode(self::DELIMITER, $out) . self::EOL;
    }

    /**
     * Convert an assembled UTF-8 document to the target encoding.
     */
    public static function encode(string $content, string $encoding): string
    {
        if ($encoding === self::ENCODING_UTF8_BOM) {
            return self::UTF8_BOM . $content;
        }

        // `//TRANSLIT` rather than `//IGNORE`: a character that cannot be represented should
        // degrade to something readable, not vanish from the middle of a customer's name.
        $converted = @iconv('UTF-8', 'CP1252//TRANSLIT', $content);

        return $converted === false ? $content : $converted;
    }

    /**
     * The file extension and MIME type a batch downloads as.
     */
    public static function contentType(string $encoding): string
    {
        return $encoding === self::ENCODING_UTF8_BOM
            ? 'text/csv; charset=utf-8'
            : 'text/csv; charset=windows-1252';
    }

    /**
     * @return string[]
     */
    public static function encodings(): array
    {
        return [self::ENCODING_CP1252, self::ENCODING_UTF8_BOM];
    }
}
