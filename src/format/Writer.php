<?php

namespace justinholtweb\datevz\format;

use InvalidArgumentException;

/**
 * Turns a header line, a column layout and a list of keyed rows into a DATEV file.
 *
 * The one rule enforced here: a row may only use keys the layout declares, and every row comes
 * out exactly as wide as the layout. A file whose data lines disagree with the column count in
 * its header is rejected by DATEV wholesale, with an error message that does not say which line.
 */
abstract class Writer
{
    /**
     * @param array<int, array{value: string, quote: bool}> $headerCells
     * @param array<int, array{key: string|null, label: string, type: string}> $fields
     * @param array<int, array<string, string>> $rows
     */
    public static function build(
        array $headerCells,
        array $fields,
        array $rows,
    ): string {
        $content = Csv::line($headerCells);
        $content .= Csv::line(array_map(
            static fn(array $field): array => ['value' => $field['label'], 'quote' => true],
            $fields,
        ));

        $writable = array_flip(Fields::writableKeys($fields));

        foreach ($rows as $index => $row) {
            foreach (array_keys($row) as $key) {
                if (!isset($writable[$key])) {
                    throw new InvalidArgumentException("Row $index sets unknown DATEV field \"$key\".");
                }
            }

            $content .= Csv::line(self::cellsFor($fields, $row));
        }

        // Returned as UTF-8. The DATEV encoding is applied on the way out of the door — see
        // `models\Batch::encodedContent()` — so what is stored stays readable in a database
        // whose columns are UTF-8, and the conversion happens once, where the file is delivered.
        return $content;
    }

    /**
     * @param array<int, array{key: string|null, label: string, type: string}> $fields
     * @param array<string, string> $row
     * @return array<int, array{value: string, quote: bool}>
     */
    public static function cellsFor(array $fields, array $row): array
    {
        $cells = [];

        foreach ($fields as $field) {
            $key = $field['key'];
            $value = $key !== null ? (string)($row[$key] ?? '') : '';

            $cells[] = [
                'value' => $value,
                'quote' => $field['type'] === Fields::TYPE_TEXT,
            ];
        }

        return $cells;
    }
}
