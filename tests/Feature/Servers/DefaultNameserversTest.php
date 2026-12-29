<?php

use App\Services\Servers\VmSyncService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

$sentNameserver = fn () => Http::recorded(fn (Request $request): bool => $request->method() === 'PUT'
    && str_ends_with($request->url(), '/config')
    && isset($request['nameserver']))->isNotEmpty();

it('gives a guest built from an image its node\'s nameservers', function () {
    fakeProxmox(['*/firewall/ipset*' => Http::response(['data' => []])]);
    [, $node, $server] = createServerModel();
    $node->update(['nameservers' => ['9.9.9.9', '149.112.112.112']]);

    app(VmSyncService::class)->handle($server->refresh(), freshGuest: true);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && str_ends_with($request->url(), '/config')
        && ($request->data()['nameserver'] ?? null) === '9.9.9.9 149.112.112.112');
});

it('leaves a built server\'s nameservers alone when its build changes', function () use ($sentNameserver) {
    fakeProxmox(['*/firewall/ipset*' => Http::response(['data' => []])]);
    [, $node, $server] = createServerModel();
    $node->update(['nameservers' => ['9.9.9.9']]);

    app(VmSyncService::class)->handle($server->refresh());

    expect($sentNameserver())->toBeFalse();
});
