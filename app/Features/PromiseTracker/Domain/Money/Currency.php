<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Money;

use App\Features\PromiseTracker\Domain\StringNormalizer;
use InvalidArgumentException;
use ReflectionClass;
use RuntimeException;

final class Currency
{
    /** @var array<string, string>|null */
    private static ?array $optionsCache = null;

    /** @var array<string, int>|null */
    private static ?array $precisionCache = null;

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::options());
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        if (self::$optionsCache === null) {
            self::catalogue();
        }

        return self::$optionsCache ?? [];
    }

    public static function isSupported(?string $code): bool
    {
        return $code !== null && array_key_exists(StringNormalizer::uppercase($code), self::options());
    }

    public static function label(?string $code): string
    {
        return self::options()[StringNormalizer::uppercase((string) $code)] ?? (string) $code;
    }

    public static function precisionFor(string $code): int
    {
        $normalized = StringNormalizer::uppercaseTrimmed($code);

        if (self::$precisionCache === null) {
            self::catalogue();
        }

        if (! isset(self::$precisionCache[$normalized])) {
            throw new InvalidArgumentException('Choose a supported currency.');
        }

        return self::$precisionCache[$normalized];
    }

    private static function catalogue(): void
    {
        $modelFile = new ReflectionClass(\AIArmada\CommerceSupport\Features\ReferenceData\Models\Currency::class)->getFileName();
        $path = $modelFile === false ? '' : dirname($modelFile, 5).'/resources/data/currencies.php';

        if ($path === '' || ! is_file($path)) {
            throw new RuntimeException('Canonical currency catalogue is unavailable.');
        }

        /** @var mixed $rows */
        $rows = require $path;

        if (! is_array($rows)) {
            throw new RuntimeException('Canonical currency catalogue is invalid.');
        }

        $options = [];
        $precisions = [];

        foreach ($rows as $row) {
            if (! is_array($row) || ! isset($row['code']) || ! is_string($row['code'])) {
                continue;
            }

            $code = StringNormalizer::uppercaseTrimmed($row['code']);
            $options[$code] = isset($row['name']) && is_string($row['name']) && $row['name'] !== '' ? $row['name'] : $code;
            $precisions[$code] = isset($row['precision']) && is_int($row['precision']) ? $row['precision'] : 2;
        }

        if ($options === []) {
            throw new RuntimeException('Canonical currency catalogue is empty.');
        }

        self::$optionsCache = $options;
        self::$precisionCache = $precisions;
    }
}
