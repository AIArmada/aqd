<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use RuntimeException;

final class CsvRowWriter
{
    /**
     * @param  resource  $handle
     * @param  list<mixed>  $row
     */
    public static function write($handle, array $row): void
    {
        $safeRow = array_map(static function (mixed $value): mixed {
            if (is_string($value) && preg_match('/^(?:[\x00-\x20\p{Z}\x{FEFF}]*[=+\-@＝＋－＠]|[\x00-\x20\p{Z}\x{FEFF}]*[\t\r\n])/u', $value) !== 0) {
                return "'".$value;
            }

            return $value;
        }, $row);

        if (fputcsv($handle, $safeRow, escape: '') === false) {
            throw new RuntimeException('The CSV row could not be written.');
        }
    }
}
