<?php

use App\Enums\Server\HostKeyType;
use App\Support\SshPublicKey;

// Throwaway keys made with ssh-keygen; the fingerprints are what `ssh-keygen -l` printed for them.
const TEST_ED25519_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIP1vFWsSen5FX4a/2p1vDsxDM6/D+YXymHqaMSsRdHcT';
const TEST_ECDSA_256_KEY = 'ecdsa-sha2-nistp256 AAAAE2VjZHNhLXNoYTItbmlzdHAyNTYAAAAIbmlzdHAyNTYAAABBBCRKhcea98q0ab992AkUGe4cJRV7OHoJ+8cOl39mLXj6e5TMI7Pp9N5Pjd0dOiG3dPR6tH+zLaL4G8kKmfpDNMA=';
const TEST_ECDSA_384_KEY = 'ecdsa-sha2-nistp384 AAAAE2VjZHNhLXNoYTItbmlzdHAzODQAAAAIbmlzdHAzODQAAABhBATL+4A7l39zFQaViLVD01siqrGr+iWy/XpzR14fnbeIyjbjC/8aIZTFo1LXGj7cr5SIm9unZ08+xLPCA788wcFXLJ315cnub+OMPNegnsSTscsgYBCgil2j76b0NwW8ZQ==';
const TEST_RSA_3072_KEY = 'ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABgQDuZOxXIKQkqqdNISzaRgctuD7uub7joKxZW3UF6wD422Kusmac8Tv9IijfdO2Y+NGU0E1gZZNHWciHYroPKoeo4+Qu/Z9zCh01UELBmfA5XHTNKR3netmqt+2DiZouUIcfRJcA/lVnECZWfRQ1Mfd8RvVqD/fBxQJR3evGpvS2GSy/QLz4OzZtAy/xi8odupxDM1eJktl3AFcezpyJnSYypENSaF4egJI9jxfWnU8j0wCWcuTvROksHW5L6sPVPLnjKUB53sgKIcAsNpPpuWJauW7afFtarMxD6st63PBVHzFMN4RrPYyAgPovF77h7nLC8Rf7KIBBM8XemHK/Ykh0ArLBeZ/lU7dJ6Yx5bJJ8MZT+GojSWSkLjJXnPqxqhW3IBl7xJJocXnsaJfkNio0vI6/3omADrfcAGk/RWILe+3YSQ2+a/6h8OiwAwsAY+4H+2WOGX7gOYkypaLNNLxCPRuf5JeMToI+0/DL77WVqb8/F1iMh5gLJy/eItrBs9Y8=';

/** An SSH wire-format string: a big-endian length, then the bytes. */
function sshWireString(string $value): string
{
    return pack('N', strlen($value)).$value;
}

it('reads the type, size and fingerprint ssh-keygen gives', function (string $line, HostKeyType $type, int $bits, string $fingerprint): void {
    $key = SshPublicKey::parse($line);

    expect($key)->not->toBeNull()
        ->and($key->type)->toBe($type)
        ->and($key->bits)->toBe($bits)
        ->and($key->fingerprint())->toBe($fingerprint);
})->with([
    'ed25519' => [TEST_ED25519_KEY, HostKeyType::ED25519, 256, 'SHA256:I1QK8qn9TGsbxuJmIH2Ss1P8UJOy3+nJFA0h/Ai9JtQ'],
    'ecdsa p-256' => [TEST_ECDSA_256_KEY, HostKeyType::ECDSA, 256, 'SHA256:cCh+eMk+kbCBvBfDWo3hev9329oqafKShKLN1MmPi3E'],
    'ecdsa p-384' => [TEST_ECDSA_384_KEY, HostKeyType::ECDSA, 384, 'SHA256:qSwvEGugWdk58wefl737WcUqrB9usyMUczdE9e6seMM'],
    'rsa 3072' => [TEST_RSA_3072_KEY, HostKeyType::RSA, 3072, 'SHA256:OeDADjzP5xPltML6h+7zQ/ma5VHpQuIHYNiABusH8OA'],
]);

it('reads a key file with its comment and trailing newline', function (): void {
    $key = SshPublicKey::parse(TEST_ED25519_KEY." root@web-01\n");

    expect($key?->line())->toBe(TEST_ED25519_KEY);
});

it('refuses a blob that names another algorithm than its line', function (): void {
    // The ed25519 blob behind an RSA label.
    $blob = explode(' ', TEST_ED25519_KEY)[1];

    expect(SshPublicKey::parse("ssh-rsa {$blob}"))->toBeNull();
});

it('refuses an ECDSA blob on another curve than its algorithm', function (): void {
    $blob = sshWireString('ecdsa-sha2-nistp384').sshWireString('nistp256').sshWireString(str_repeat("\x04", 65));

    expect(SshPublicKey::parse('ecdsa-sha2-nistp384 '.base64_encode($blob)))->toBeNull();
});

it('refuses what is not a key it shows', function (string $line): void {
    expect(SshPublicKey::parse($line))->toBeNull();
})->with([
    'nothing' => [''],
    'no blob' => ['ssh-ed25519'],
    'not base64' => ['ssh-ed25519 not*base64'],
    'cut short' => ['ssh-ed25519 '.base64_encode(substr(base64_decode(explode(' ', TEST_ED25519_KEY)[1]), 0, 30))],
    'dsa' => ['ssh-dss '.base64_encode(sshWireString('ssh-dss'))],
    'an error page' => ["<html>\n<body>Not found</body>\n</html>"],
]);
