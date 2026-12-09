<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\LoanLoans;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Every route in module.json must name a controller method that exists, is
 * public, and is written as `Class@method`. The kernel fails the boot on a
 * malformed handler, but only when the module is loaded; this catches a typo
 * here, without a boot.
 */
#[CoversNothing]
final class ModuleRoutesTest extends TestCase
{
    /** @return array<string, array<string, mixed>> */
    private static function routes(): array
    {
        $module = json_decode((string) file_get_contents(dirname(__DIR__) . '/module.json'), true, 512, JSON_THROW_ON_ERROR);

        $byName = [];
        foreach ($module['routes'] as $route) {
            $byName[(string) $route['name']] = $route;
        }

        return $byName;
    }

    public function test_every_handler_is_a_public_method_on_an_existing_controller(): void
    {
        foreach (self::routes() as $name => $route) {
            self::assertSame(1, substr_count((string) $route['handler'], '@'), "{$name}: one '@'");
            [$class, $method] = explode('@', (string) $route['handler']);

            self::assertTrue(class_exists($class), "{$name}: {$class} must exist");
            self::assertTrue(method_exists($class, $method), "{$name}: {$class}::{$method} must exist");
            self::assertTrue((new \ReflectionMethod($class, $method))->isPublic(), "{$name}: {$method} must be public");
        }
    }

    public function test_the_four_read_models_are_routed_under_the_loans_prefix(): void
    {
        $routes = self::routes();

        self::assertSame('GET', $routes['loans.installments']['method']);
        self::assertSame('/{id:num}/installments', $routes['loans.installments']['path']);
        self::assertSame('GET', $routes['loans.timeline']['method']);
        self::assertSame('/{id:num}/timeline', $routes['loans.timeline']['path']);
        self::assertSame('GET', $routes['loans.position']['method']);
        self::assertSame('/{id:num}/position', $routes['loans.position']['path']);
        self::assertSame('GET', $routes['loans.eligibility']['method']);
        self::assertSame('/eligibility', $routes['loans.eligibility']['path']);
    }

    public function test_every_route_name_is_declared_once(): void
    {
        $module = json_decode((string) file_get_contents(dirname(__DIR__) . '/module.json'), true, 512, JSON_THROW_ON_ERROR);
        $names  = array_column($module['routes'], 'name');

        self::assertSame(count($names), count(array_unique($names)));
    }
}
