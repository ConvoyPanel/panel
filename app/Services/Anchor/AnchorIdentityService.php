<?php

namespace App\Services\Anchor;

use App\Extensions\Lcobucci\JWT\Validation\Clock;
use App\Models\Node;
use App\Models\Relay;
use App\Support\Anchor\AnchorProtocol;
use DateInterval;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Constraint\StrictValidAt;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Finds whichever record owns a bearer credential.
 *
 * An agent lives on a node and a relay has its own row, so the lookup asks
 * both. The uuid is unique within each table and is generated per
 * installation, so a collision across them is not a case worth handling; the
 * first hit is the answer.
 *
 * Current Anchors sign each heartbeat with the installation secret, as a JWT
 * naming the installation in `sub` and pinning the body's SHA-256, so the
 * secret itself never crosses the wire, and each token is accepted once.
 * Older ones send `<uuid>.<secret>`, which is still accepted.
 */
class AnchorIdentityService
{
    /** How far the agent's clock may be from the panel's. */
    private const CLOCK_LEEWAY = 'PT60S';

    /** @return Node|Relay|null */
    public function resolve(?string $bearer, string $body = ''): mixed
    {
        if ($bearer !== null && substr_count($bearer, '.') === 2) {
            return $this->resolveToken($bearer, $body);
        }

        [$uuid, $secret] = array_pad(explode('.', $bearer ?? '', 2), 2, null);

        if ($uuid === null || $secret === null) {
            return null;
        }

        $installation = $this->find($uuid);

        if ($installation === null) {
            return null;
        }

        $known = $installation->anchorSecret();

        // hash_equals over a plain comparison for the usual reason, and a null
        // guard because a node row can exist with no agent at all.
        return $known !== null && hash_equals($known, $secret) ? $installation : null;
    }

    /**
     * A heartbeat token: signed with the secret of the installation its `sub`
     * names, for the heartbeat audience, current, and for exactly this body.
     *
     * @return Node|Relay|null
     */
    private function resolveToken(string $token, string $body): mixed
    {
        // Parsed before it is verified, only to learn whose secret verifies it.
        try {
            $parsed = (new Parser(new JoseEncoder))->parse($token);
        } catch (Throwable) {
            return null;
        }

        if (! $parsed instanceof UnencryptedToken) {
            return null;
        }

        $uuid = $parsed->claims()->get('sub');
        if (! is_string($uuid) || $uuid === '') {
            return null;
        }

        $installation = $this->find($uuid);
        $secret = $installation?->anchorSecret();
        if ($installation === null || $secret === null || $secret === '') {
            return null;
        }

        $config = Configuration::forSymmetricSigner(new Sha256, InMemory::plainText($secret));

        try {
            $valid = $config->validator()->validate(
                $parsed,
                new SignedWith($config->signer(), $config->signingKey()),
                new StrictValidAt(new Clock, new DateInterval(self::CLOCK_LEEWAY)),
                new PermittedFor(AnchorProtocol::HEARTBEAT_AUDIENCE),
            );
        } catch (Throwable) {
            return null;
        }

        $digest = $parsed->claims()->get('sha256');
        $jti = $parsed->claims()->get('jti');

        if (! $valid || ! is_string($digest) || ! hash_equals(hash('sha256', $body), strtolower($digest))
            || ! is_string($jti) || $jti === '' || strlen($jti) > 128) {
            return null;
        }

        // A token is good for two minutes, so one captured on the way could be
        // sent again in that time. Each is accepted once.
        if (! Cache::add('anchor:heartbeat-jti:'.$uuid.':'.$jti, true, AnchorProtocol::HEARTBEAT_JTI_TTL_SECONDS)) {
            throw new HttpException(401, 'This heartbeat token was already used.', null, [
                'WWW-Authenticate' => 'Bearer',
            ]);
        }

        return $installation;
    }

    /**
     * The installation with this uuid. Anything that is not a uuid names none,
     * and is not handed to a uuid column, which would fail the request with a
     * database error instead of a 401.
     *
     * @return Node|Relay|null
     */
    private function find(string $uuid): mixed
    {
        if (! Str::isUuid($uuid)) {
            return null;
        }

        return Node::query()->where('agent_uuid', $uuid)->first()
            ?? Relay::query()->where('uuid', $uuid)->first();
    }
}
