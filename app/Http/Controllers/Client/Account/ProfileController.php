<?php

namespace App\Http\Controllers\Client\Account;

use App\Data\User\UserData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Client\UpdateEmailRequest;
use App\Http\Requests\Client\UpdateProfileRequest;
use App\Services\Users\AccountPolicyResolver;
use App\Services\Users\EmailChangeService;

/**
 * The account's own name and email.
 *
 * Split across two endpoints because they are not equally dangerous. A display
 * name is cosmetic; an email address is where a password reset lands, so
 * changing it is gated on a confirmed identity in the route table -- the same
 * bar as minting an API key.
 */
class ProfileController
{
    public function __construct(
        private AccountPolicyResolver $policy,
        private EmailChangeService $emailChanges,
    ) {}

    public function update(UpdateProfileRequest $request)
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

    /**
     * With a mail server, this only sends the link: the address changes once it is opened, and
     * `pendingEmail` holds it until then.
     */
    public function updateEmail(UpdateEmailRequest $request)
    {
        $user = $request->user();

        $this->emailChanges->request($user, $request->validated('email'), $request->ip());

        return UserData::forSelf($user, $this->policy->for($user));
    }
}
