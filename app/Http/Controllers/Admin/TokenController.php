<?php

namespace App\Http\Controllers\Admin;

use App\Data\PaginationMeta;
use App\Data\User\ApiKeyData;
use App\Enums\Api\ApiKeyType;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Admin\Tokens\StoreTokenRequest;
use App\Http\Requests\Admin\Tokens\UpdateTokenRequest;
use App\Models\PersonalAccessToken;
use App\Models\Sorts\SortsByExpression;
use App\Services\Api\CreateApplicationTokenService;
use App\Support\PerPage;
use Illuminate\Http\Request;
use LogicException;
use Spatie\QueryBuilder\QueryBuilder;

class TokenController
{
    public function __construct(
        private CreateApplicationTokenService $createApplicationToken,
    ) {}

    public function index(Request $request)
    {
        $tokens = QueryBuilder::for(PersonalAccessToken::query())
            ->with('createdBy.adminRole')
            ->defaultSort('-id')
            ->allowedSorts([
                'id',
                SortsByExpression::text('name', 'personal_access_tokens.name'),
                SortsByExpression::text('createdBy', '(select name from users where users.id = personal_access_tokens.created_by)'),
                SortsByExpression::named('lastUsedAt', 'personal_access_tokens.last_used_at'),
                SortsByExpression::named('expiresAt', 'personal_access_tokens.expires_at'),
            ])
            ->where('personal_access_tokens.type', ApiKeyType::APPLICATION->value)
            ->paginate(PerPage::from($request))->appends(
                $request->query(),
            );

        return PaginationMeta::paginate($tokens, ApiKeyData::class);
    }

    public function store(StoreTokenRequest $request)
    {
        $newToken = $this->createApplicationToken->handle(
            $request->user(),
            $request->name,
            $request->abilities(),
            $request->allowedNetworks(),
            $request->expiresAt(),
        );

        if (! $newToken->accessToken instanceof PersonalAccessToken) {
            throw new LogicException('Sanctum is not using the application personal access token model.');
        }

        $newToken->accessToken->loadMissing('createdBy');

        // A panel-wide token is the broadest credential the system issues, so its abilities and
        // network restrictions are recorded in full. The plaintext token never is.
        Audit::record(
            AuditEvent::ADMIN_TOKEN_CREATED,
            subject: $newToken->accessToken,
            properties: [
                'name' => $newToken->accessToken->name,
                'abilities' => $newToken->accessToken->abilities,
                'allowed_networks' => $newToken->accessToken->allowed_networks,
                'expires_at' => $newToken->accessToken->expires_at?->toIso8601String(),
            ],
        );

        return ApiKeyData::fromModel($newToken->accessToken, $newToken->plainTextToken);
    }

    public function update(UpdateTokenRequest $request, PersonalAccessToken $token)
    {
        abort_unless($token->type === ApiKeyType::APPLICATION, 404);

        $token->update(['allowed_networks' => $request->allowedNetworks()]);
        $token->loadMissing('createdBy');

        Audit::record(
            AuditEvent::ADMIN_TOKEN_UPDATED,
            subject: $token,
            properties: [
                'name' => $token->name,
                'allowed_networks' => $token->allowed_networks,
            ],
        );

        return ApiKeyData::fromModel($token);
    }

    public function destroy(PersonalAccessToken $token)
    {
        abort_unless($token->type === ApiKeyType::APPLICATION, 404);

        $name = $token->name;

        $token->delete();

        Audit::record(
            AuditEvent::ADMIN_TOKEN_DELETED,
            subject: $token,
            properties: ['name' => $name],
        );

        return response()->noContent();
    }
}
