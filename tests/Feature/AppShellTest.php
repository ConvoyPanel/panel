<?php

use Illuminate\Foundation\Vite;

beforeEach(function () {
    $this->mock(Vite::class, function ($mock) {
        $mock->shouldReceive('isRunningHot')->andReturnFalse()->byDefault();
        $mock->shouldReceive('reactRefresh')->andReturn('');
        $mock->shouldReceive('asset')->andReturnUsing(fn (string $path) => "/build/{$path}");
        $mock->shouldReceive('__invoke')->andReturn('<script src="/build/app.js"></script>');
    });
});

it('sets the theme before it loads a style or a script', function () {
    $this->get('/')
        ->assertOk()
        ->assertSeeInOrder([
            'html.dark { color-scheme: dark;',
            "localStorage.getItem('theme')",
            '<script src="/build/app.js">',
        ], escape: false);
});

it('asks for the fonts of the first text before the app', function () {
    $this->get('/')
        ->assertSeeInOrder([
            'geist-sans-latin-400-normal.woff2',
            'geist-sans-latin-500-normal.woff2',
            'geist-sans-latin-600-normal.woff2',
            '<script src="/build/app.js">',
        ], escape: false);
});

it('leaves the fonts to the dev server while that runs', function () {
    app(Vite::class)->shouldReceive('isRunningHot')->andReturnTrue();

    $this->get('/')
        ->assertOk()
        ->assertDontSee('rel="preload"', escape: false);
});
