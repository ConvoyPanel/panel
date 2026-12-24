<?php

namespace App\Http\Controllers\Admin\Settings;

use App\Data\Admin\Settings\NameserverSettingsData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Admin\Settings\UpdateNameserverSettingsRequest;
use App\Settings\NameserverSettings;

class NameserverSettingsController
{
    public function show(NameserverSettings $settings): NameserverSettingsData
    {
        return NameserverSettingsData::fromSettings($settings);
    }

    public function update(UpdateNameserverSettingsRequest $request, NameserverSettings $settings): NameserverSettingsData
    {
        $settings->ipv4 = $request->validated('ipv4');
        $settings->ipv6 = $request->validated('ipv6');
        $settings->save();

        Audit::record(
            AuditEvent::ADMIN_SETTINGS_NAMESERVERS_UPDATED,
            properties: ['nameservers' => [...$settings->ipv4, ...$settings->ipv6]],
        );

        return NameserverSettingsData::fromSettings($settings);
    }
}
