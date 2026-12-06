<?php

namespace App\Http\Controllers\Admin\Settings;

use App\Data\Admin\Settings\AnchorSettingsData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Admin\Settings\UpdateAnchorSettingsRequest;
use App\Settings\AnchorSettings;

class AnchorSettingsController
{
    public function show(AnchorSettings $settings): AnchorSettingsData
    {
        return AnchorSettingsData::fromSettings($settings);
    }

    public function update(
        UpdateAnchorSettingsRequest $request,
        AnchorSettings $settings,
    ): AnchorSettingsData {
        if ($request->has('panel_url')) {
            // Stored as '' rather than null so the setting's shape never
            // changes; an empty value is what makes the cascade fall through
            // to APP_URL.
            $settings->panel_url = rtrim((string) $request->input('panel_url'), '/');
        }

        if ($request->has('default_relay_id')) {
            $settings->default_relay_id = $request->filled('default_relay_id')
                ? $request->integer('default_relay_id')
                : null;
        }

        $settings->save();

        Audit::record(
            AuditEvent::ADMIN_SETTINGS_ANCHOR_UPDATED,
            properties: [
                'panel_url' => $settings->panel_url ?: null,
                'default_relay_id' => $settings->default_relay_id,
            ],
        );

        return AnchorSettingsData::fromSettings($settings);
    }
}
