<?php

use Illuminate\Foundation\Vite;

beforeEach(function (): void {
    $this->mock(Vite::class, function ($mock): void {
        $mock->shouldReceive('isRunningHot')->andReturnFalse()->byDefault();
        $mock->shouldReceive('reactRefresh')->andReturn('');
        $mock->shouldReceive('asset')->andReturnUsing(fn (string $path) => "/build/{$path}");
        $mock->shouldReceive('__invoke')->andReturn('<script src="/build/app.js"></script>');
    });
});

it('sets the theme before it loads a style or a script', function (): void {
    $this->get('/')
        ->assertOk()
        ->assertSeeInOrder([
            'html.dark { color-scheme: dark;',
            "localStorage.getItem('theme')",
            '<script src="/build/app.js">',
        ], escape: false);
});

it('asks for the fonts of the first text before the app', function (): void {
    $this->get('/')
        ->assertSeeInOrder([
            'geist-sans-latin-400-normal.woff2',
            'geist-sans-latin-500-normal.woff2',
            'geist-sans-latin-600-normal.woff2',
            '<script src="/build/app.js">',
        ], escape: false);
});

it('leaves the fonts to the dev server while that runs', function (): void {
    app(Vite::class)->shouldReceive('isRunningHot')->andReturnTrue();

    $this->get('/')
        ->assertOk()
        ->assertDontSee('rel="preload"', escape: false);
});

it('can be added to the home screen of a phone', function (): void {
    $this->get('/')
        ->assertSee('viewport-fit=cover', escape: false)
        ->assertSee('<link rel="apple-touch-icon" href="'.asset('apple-touch-icon.png').'">', escape: false)
        ->assertSee('<link rel="manifest" href="'.asset('manifest.webmanifest').'">', escape: false)
        ->assertSee('<meta name="theme-color" content="#ffffff">', escape: false);

    $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);

    expect($manifest)
        ->name->toBe('Convoy')
        ->display->toBe('standalone')
        ->start_url->toBe('/');

    foreach ($manifest['icons'] as $icon) {
        [$width, $height] = getimagesize(public_path($icon['src']));

        expect("{$width}x{$height}")->toBe($icon['sizes']);
    }

    // iOS paints whatever is see-through black.
    expect(array_slice(getimagesize(public_path('apple-touch-icon.png')), 0, 2))->toBe([180, 180]);
});
