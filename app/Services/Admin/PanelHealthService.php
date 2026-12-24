<?php

namespace App\Services\Admin;

use App\Data\Admin\Overview\PanelHealthData;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/** What can go wrong with the panel's own install, for the dashboard to say before it does. */
class PanelHealthService
{
    public function check(Request $request): PanelHealthData
    {
        $total = @disk_total_space(storage_path());
        $free = @disk_free_space(storage_path());

        return new PanelHealthData(
            diskPercent: $total && $free !== false ? round((1 - $free / $total) * 100, 1) : null,
            diskFree: $free === false ? null : (int) $free,
            certificateExpiresAt: $this->certificateExpiry(storage_path('tls/own/panel.pem')),
            untrustedProxy: $this->untrustedProxy($request),
        );
    }

    /** The certificate `convoy up` copies from the install's tls directory. */
    public function certificateExpiry(string $file): ?CarbonImmutable
    {
        $certificate = is_file($file) ? openssl_x509_parse((string) file_get_contents($file)) : false;

        return $certificate === false ? null : CarbonImmutable::createFromTimestamp($certificate['validTo_time_t']);
    }

    /**
     * A proxy in front of the panel says so with X-Forwarded-For. One the panel doesn't trust gives
     * every visitor its own address. Only for private addresses: that's where a proxy on this
     * machine or network answers from, and anyone else can send the header themselves.
     */
    private function untrustedProxy(Request $request): ?string
    {
        $address = (string) $request->server->get('REMOTE_ADDR');

        return $request->headers->has('X-Forwarded-For')
            && ! $request->isFromTrustedProxy()
            && IpUtils::isPrivateIp($address)
                ? $address
                : null;
    }
}
