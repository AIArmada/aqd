<?php

use App\Features\PromiseTracker\Domain\Queries\CsvRowWriter;

test('spreadsheet formula escaping handles leading BOM and malformed UTF-8 safely', function () {
    $stream = fopen('php://temp', 'w+');
    $values = ["\u{FEFF}=SUM(1,2)", "\xFF=1+1", 'plain text'];
    CsvRowWriter::write($stream, $values);
    rewind($stream);
    expect(fgetcsv($stream, escape: ''))->toBe(["'".$values[0], "'".$values[1], $values[2]]);
    fclose($stream);
});
