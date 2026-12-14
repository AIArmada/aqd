<?php

use App\Features\PromiseTracker\Domain\Queries\CsvRowWriter;
use OverflowException;

test('csv rows fail closed once the byte limit is exceeded', function () {
    $stream = fopen('php://temp', 'w+');

    expect(fn () => CsvRowWriter::write($stream, [str_repeat('x', 512)], 128))
        ->toThrow(OverflowException::class);

    fclose($stream);
});

test('spreadsheet formula escaping handles leading BOM and malformed UTF-8 safely', function () {
    $stream = fopen('php://temp', 'w+');
    $values = ["\u{FEFF}=SUM(1,2)", "\xFF=1+1", 'plain text'];
    CsvRowWriter::write($stream, $values);
    rewind($stream);
    expect(fgetcsv($stream, escape: ''))->toBe(["'".$values[0], "'".$values[1], $values[2]]);
    fclose($stream);
});
