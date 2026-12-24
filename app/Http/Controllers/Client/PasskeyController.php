<?php

namespace App\Http\Controllers\Client;

use App\Actions\Auth\GeneratePasskeyRegisterOptionsAction;
use App\Actions\Auth\StorePasskeyAction;
use App\Data\User\PasskeyData;
use App\Enums\Audit\AuditEvent;
use App\Exceptions\Http\RefusedException;
use App\Facades\Audit;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\Passkeys\RenamePasskeyRequest;
use App\Models\Passkey;
use Illuminate\Http\Request;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Fortify;
use Spatie\LaravelData\DataCollection;

class PasskeyController extends Controller
{
    public function __construct(
        private GeneratePasskeyRegisterOptionsAction $generateOptionsAction,
        private StorePasskeyAction $storeAction,
    ) {}

    public function index(Request $request)
    {
        return PasskeyData::collect($request->user()->passkeys, DataCollection::class);
    }

    public function create(Request $request)
    {
        $options = $this->generateOptionsAction->execute($request->user());

        $request->session()->put('passkeys.registration-options', $options);

        return $options;
    }

    public function store(Request $request, GenerateNewRecoveryCodes $generateRecoveryCodes)
    {
        // Taken out as it's read: each set of options is for one attempt.
        $options = $request->session()->pull('passkeys.registration-options');

        if (! is_string($options)) {
            throw RefusedException::conflict('passkey_request_expired', __('This passkey request expired. Start adding the passkey again.'));
        }

        $recoveryCodesCreated = empty($request->user()->two_factor_recovery_codes);
        $passkey = $this->storeAction->execute(
            authenticatable: $request->user(),
            passkeyJson: $request->getContent(),
            passkeyOptionsJson: $options,
            hostName: $request->getHost(),
        );

        if ($recoveryCodesCreated) {
            $generateRecoveryCodes($request->user());
        }

        Audit::record(
            AuditEvent::ACCOUNT_PASSKEY_CREATED,
            subject: $request->user(),
            properties: [
                'name' => $passkey->name,
                // Worth recording separately: it means the account gained its first second factor,
                // not just another one.
                'recovery_codes_created' => $recoveryCodesCreated,
            ],
        );

        return response()->json([
            'data' => PasskeyData::from($passkey),
            'meta' => [
                'recovery_codes' => $recoveryCodesCreated
                    ? json_decode(Fortify::currentEncrypter()->decrypt(
                        $request->user()->fresh()->two_factor_recovery_codes,
                    ), true)
                    : null,
            ],
        ]);
    }

    public function rename(RenamePasskeyRequest $request, Passkey $passkey)
    {
        $previousName = $passkey->name;

        $passkey->update($request->validated());

        Audit::record(
            AuditEvent::ACCOUNT_PASSKEY_RENAMED,
            subject: $request->user(),
            properties: ['from' => $previousName, 'to' => $passkey->name],
        );

        return PasskeyData::from($passkey);
    }

    public function destroy(Passkey $passkey)
    {
        $user = $passkey->user;
        $name = $passkey->name;
        $passkey->delete();

        $secondFactorRemoved = ! $user->passkeys()->exists() && empty($user->two_factor_secret);

        if ($secondFactorRemoved) {
            $user->forceFill(['two_factor_recovery_codes' => null])->save();
        }

        Audit::record(
            AuditEvent::ACCOUNT_PASSKEY_DELETED,
            subject: $user,
            properties: [
                'name' => $name,
                // True means the account no longer has any second factor at all.
                'left_without_second_factor' => $secondFactorRemoved,
            ],
        );

        return response()->noContent();
    }
}
