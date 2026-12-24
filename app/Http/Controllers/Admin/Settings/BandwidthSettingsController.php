<?php

namespace App\Http\Controllers\Admin\Settings;

use App\Data\Admin\Settings\BandwidthSettingsData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\OveragePenaltyAction;
use App\Facades\Audit;
use App\Http\Requests\Admin\Settings\UpdateBandwidthSettingsRequest;
use App\Services\Servers\OveragePenaltyResolver;
use App\Settings\BandwidthSettings;

class BandwidthSettingsController
{
    public function show(BandwidthSettings $settings, OveragePenaltyResolver $resolver): BandwidthSettingsData
    {
        return $this->present($settings, $resolver);
    }

    public function update(
        UpdateBandwidthSettingsRequest $request,
        BandwidthSettings $settings,
        OveragePenaltyResolver $resolver,
    ): BandwidthSettingsData {
        $action = OveragePenaltyAction::from($request->input('overage_penalty.action'));

        $settings->overage_action = $action->value;

        // Leave the stored rate alone for `disconnect` — it is not part of that
        // penalty, and preserving it means flipping back to throttle restores
        // the operator's previous figure instead of a default.
        if ($action === OveragePenaltyAction::THROTTLE) {
            $settings->overage_rate = (int) $request->input('overage_penalty.rate');
        }

        if ($request->has('send_usage_emails')) {
            $settings->send_usage_emails = $request->boolean('send_usage_emails');
        }

        $settings->save();

        // No subject: this is panel-wide configuration, not an action on a record.
        Audit::record(
            AuditEvent::ADMIN_SETTINGS_BANDWIDTH_UPDATED,
            properties: [
                'overage_action' => $settings->overage_action,
                'overage_rate' => $settings->overage_rate,
                'send_usage_emails' => $settings->send_usage_emails,
            ],
        );

        return $this->present($settings, $resolver);
    }

    private function present(BandwidthSettings $settings, OveragePenaltyResolver $resolver): BandwidthSettingsData
    {
        return new BandwidthSettingsData(
            // Read through the resolver so the screen and the enforcement path agree on how the
            // stored strings become a typed penalty.
            overagePenalty: $resolver->global(),
            sendUsageEmails: $settings->send_usage_emails,
        );
    }
}
