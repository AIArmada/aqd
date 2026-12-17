<?php

declare(strict_types=1);

namespace Tests\Feature;

use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\CommerceSupport\Support\ConfigExchangeRateProvider;
use AIArmada\CommerceSupport\Support\CurrencyConverter;
use Composer\Autoload\ClassLoader;
use DateTimeImmutable;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use Tests\TestCase;

final class CommerceNativeContractTest extends TestCase
{
    public function test_authz_inherits_native_defaults_without_enabling_privileged_bypass(): void
    {
        self::assertSame('', config('authz.super_admin_role'));
        self::assertFalse(config('authz.wildcard_permissions'));
        self::assertSame(['web'], config('authz.guards'));
        self::assertSame('roles', config('authz.database.tables.roles'));
        self::assertFalse(config('authz.scopes.enabled'));
        self::assertFalse(config('filament-authz.impersonate.enabled'));
        self::assertSame(Role::class, config('permission.models.role'));
        self::assertSame(Permission::class, config('permission.models.permission'));
        self::assertSame('roles', config('permission.table_names.roles'));
        self::assertSame('permissions', config('permission.table_names.permissions'));
        self::assertFalse(config('permission.teams'));
        self::assertFalse(config('permission.enable_wildcard_permission'));
        self::assertFileDoesNotExist(config_path('permission.php'));
    }

    public function test_commerce_support_fx_disclosure_is_bound_to_result_provenance(): void
    {
        config(['commerce-support.currency.exchange_rates' => [
            'base' => 'USD',
            'rates' => [],
            'history' => ['2026-01-01' => ['JPY' => 150.0, 'MYR' => 4.0]],
        ]]);

        $converter = new CurrencyConverter(new ConfigExchangeRateProvider);
        $asOf = new DateTimeImmutable('2026-01-15');

        self::assertFalse((new ReflectionMethod(CurrencyConverter::class, 'conversionDisclosure'))->isPublic());
        self::assertSame(
            ['amount_minor' => 2500, 'failure' => null, 'conversion' => ['currency' => 'USD', 'as_of' => '2026-01-15', 'source' => 'ConfigExchangeRateProvider', 'rate_dates' => ['MYR' => '2026-01-01']]],
            $converter->convertMinorResult(10000, 'MYR', 'USD', $asOf),
        );
        self::assertSame(10000, $converter->convertMinorResult(15000, 'JPY', 'USD', $asOf)['amount_minor']);
        self::assertSame(
            ['amount_minor' => 500, 'failure' => null, 'conversion' => null],
            $converter->convertMinorResult(500, 'USD', 'USD', $asOf),
        );
        self::assertSame(
            ['amount_minor' => 3000, 'failure' => null, 'conversion' => ['currency' => 'USD', 'as_of' => '2026-01-15', 'source' => 'ConfigExchangeRateProvider', 'rate_dates' => ['MYR' => '2026-01-01']]],
            $converter->totalMinorResult(['MYR' => 10000, 'USD' => 500], 'USD', $asOf),
        );
    }

    public function test_explicit_commerce_source_references_resolve_to_installed_packages(): void
    {
        $references = [];
        $loaders = ClassLoader::getRegisteredLoaders();

        foreach (['app', 'bootstrap', 'config', 'database', 'routes', 'resources/views', 'tests'] as $directory) {
            $root = base_path($directory);

            if (! is_dir($root)) {
                continue;
            }

            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                $path = $file->getPathname();

                if (! $file->isFile() || $file->getExtension() !== 'php' || str_starts_with($path, base_path('bootstrap/cache').DIRECTORY_SEPARATOR)) {
                    continue;
                }

                $tokens = token_get_all((string) file_get_contents($path));
                $tokens = array_values(array_filter($tokens, static fn ($token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));

                foreach ($tokens as $index => $token) {
                    if (! is_array($token) || ! in_array($token[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                        continue;
                    }

                    $name = ltrim($token[1], '\\');

                    if (! str_starts_with($name, 'AIArmada\\')) {
                        continue;
                    }

                    $previous = $tokens[$index - 1] ?? null;
                    $next = $tokens[$index + 1] ?? null;
                    $isImport = is_array($previous) && $previous[0] === T_USE && ($next === ';' || (is_array($next) && $next[0] === T_AS));
                    $isStaticReference = is_array($next) && $next[0] === T_DOUBLE_COLON;

                    if ($isImport || $isStaticReference) {
                        $references[$name] = substr($path, strlen(base_path()) + 1).':'.$token[2];
                    }
                }
            }
        }

        $missing = [];

        foreach ($references as $name => $location) {
            $found = false;

            foreach ($loaders as $loader) {
                if ($loader->findFile($name) !== false) {
                    $found = true;
                    break;
                }
            }

            if (! $found) {
                $missing[] = $name.' at '.$location;
            }
        }

        self::assertNotEmpty($references);
        self::assertSame([], $missing);
    }
}
