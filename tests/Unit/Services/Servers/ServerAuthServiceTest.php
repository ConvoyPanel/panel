<?php

use Convoy\Exceptions\Repository\Proxmox\ProxmoxConnectionException;
use Convoy\Services\Servers\ServerAuthService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('sets the password through cloud-init alone', function () {
    Http::fake(['*/qemu/*/config' => Http::response(['data' => null], 200)]);

    [$_, $_, $_, $server] = createServerModel();

    app(ServerAuthService::class)->updatePassword($server, 'Rt-Aa1!bcdefgh9');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->data() === ['cipassword' => 'Rt-Aa1!bcdefgh9']);
});

it('fails when Proxmox rejects the password', function () {
    Http::fake(['*/qemu/*/config' => Http::response([
        'data' => null,
        'message' => "VM 100 is locked (clone)\n",
    ], 500)]);

    [$_, $_, $_, $server] = createServerModel();

    app(ServerAuthService::class)->updatePassword($server, 'Rt-Aa1!bcdefgh9');
})->throws(ProxmoxConnectionException::class);
