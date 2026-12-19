<?php

namespace App\Http\Controllers\Client\Account;

use App\Data\User\UserData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Client\UpdateLocaleRequest;
use App\Services\Users\AccountPolicyResolver;

/**
 * The language the account sees the panel and its mail in. Not behind the account policy's
 * name lock: a billing system that owns the name has no say in which language someone reads.
 */
class LocaleController
{
    public function __construct(
        private AccountPolicyResolver $policy,
    ) {}

    public function update(UpdateLocaleRequest $request)
    {
        $user = $request->user();

        $user->update($request->validated());

        if ($user->wasChanged()) {
            Audit::record(
                AuditEvent::ACCOUNT_PROFILE_UPDATED,
                subject: $user,
                properties: ['changed' => $user->getChangedAttributeNames()],
            );
        }

        return UserData::forSelf($user, $this->policy->for($user));
    }
}
