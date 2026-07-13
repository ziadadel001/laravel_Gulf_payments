<?php

declare(strict_types=1);

/**
 * Regression guard for the installer route stubs. `payments:install --stubs` APPENDS a
 * route stub verbatim (inside a marker block) to the app's routes/web.php. A fresh
 * routes/web.php already imports `use Illuminate\Support\Facades\Route;`, so any route stub
 * that ALSO declares that import produced a fatal "Cannot use ... Route ... because the name
 * is already in use" the moment the file was loaded (the package shipped broken out of the box
 * for anyone who published the stubs).
 *
 * The fix — and the invariant this test locks — is that every appendable route stub is
 * SELF-CONTAINED: no top-level `use` imports, the Route facade + any controller referenced by
 * fully-qualified name inline, so the fragment is valid appended anywhere.
 */
/**
 * @return list<array{0: string, 1: string}> [label, absolute path] per route stub.
 */
function routeStubPaths(): array
{
    $paths = glob(dirname(__DIR__, 2).'/stubs/*/routes-*.stub');

    return array_map(static fn (string $p): array => [basename(dirname($p)).'/'.basename($p), $p], $paths ?: []);
}

it('finds the route stubs to guard', function (): void {
    // A canary: if the glob ever returns nothing, the per-stub tests would vacuously pass.
    expect(routeStubPaths())->not->toBeEmpty();
});

it('ships a route stub with NO top-level use import (the append-collision guard)', function (string $label, string $path): void {
    $body = (string) file_get_contents($path);

    // A `use ...;` here collides with routes/web.php's existing imports when appended.
    expect($body)->not->toMatch('/^\s*use\s+[^;]+;/m');

    // The Route facade is referenced by its fully-qualified name inline instead.
    expect($body)->toContain('\\Illuminate\\Support\\Facades\\Route::');
})->with(routeStubPaths());

it('produces valid PHP when appended to a Route-importing routes/web.php', function (string $label, string $path): void {
    $web = "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\n"
        ."Route::get('/', fn () => 'home');\n\n"
        ."// >>> gulf/payments:{$label}\n"
        .file_get_contents($path)."\n"
        ."// <<< gulf/payments:{$label}\n";

    $tmp = tempnam(sys_get_temp_dir(), 'gulf_routestub_').'.php';
    file_put_contents($tmp, $web);

    try {
        $output = [];
        $exit = 0;
        exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($tmp).' 2>&1', $output, $exit);

        // exit 0 = "No syntax errors detected"; a duplicate-use fatal would be a non-zero exit.
        expect($exit)->toBe(0, implode("\n", $output));
    } finally {
        @unlink($tmp);
    }
})->with(routeStubPaths());
