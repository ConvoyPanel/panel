<?php

use App\Enums\Server\FailureCause;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Anchor\AnchorRequestException;
use App\Support\FailureReason;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/*
 * What a failure message becomes before anyone sees it, from the messages the
 * alpha.4 QA saw on real nodes.
 */

it('says that a node did not answer, and not how', function (Throwable $exception): void {
    expect(FailureReason::ofCall($exception))->toBe("Convoy couldn't reach the node.");
})->with([
    'no connection' => fn () => new ConnectionException('cURL error 7: Failed to connect to pve.example.com port 2115'),
    'Proxmox does not answer Anchor' => fn () => new RequestException(new Response(new Psr7Response(595))),
]);

it('keeps what a node answered', function (): void {
    expect(FailureReason::ofCall(new AnchorRequestException('Anchor on pve2 refused the request: no space left')))
        ->toBe('Anchor on pve2 refused the request: no space left');
});

describe('cleaning', function (): void {
    it('unwraps a Proxmox error to its message', function (): void {
        // RequestException: the reason phrase, then the body Proxmox repeats it in.
        $raw = "Configuration file 'nodes/us-west/qemu-server/109.conf' does not exist:\n"
            ."{\"data\":null,\"message\":\"Configuration file 'nodes/us-west/qemu-server/109.conf' does not exist\\n\"}\n";

        expect(FailureReason::clean($raw))
            ->toBe("Configuration file 'nodes/us-west/qemu-server/109.conf' does not exist");
    });

    it('keeps cURL’s sentence and drops what is around it', function (string $raw, string $clean): void {
        expect(FailureReason::clean($raw))->toBe($clean);
    })->with([
        [
            'cURL error 7: Failed to connect to pve.example.com port 2115 after 3 ms: Could not connect to server (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://pve.example.com:2115/api/v1/pve/nodes/us-west/status',
            'Failed to connect to pve.example.com port 2115 after 3 ms: Could not connect to server',
        ],
        ['cURL error 28: Operation timed out after 15001 milliseconds', 'Operation timed out after 15001 milliseconds'],
        ["The copy stopped. cURL error 6: Could not resolve host: pve.example.com\nMore.", 'The copy stopped. Could not resolve host: pve.example.com More.'],
    ]);

    it('reads parameter errors out of the body', function (): void {
        $raw = "Parameter verification failed.:\n{\"errors\":{\"net0\":\"invalid format - missing bridge\\n\"},\"data\":null}\n";

        expect(FailureReason::clean($raw))
            ->toBe('Parameter verification failed: net0: invalid format - missing bridge');
    });

    it('puts the parameters behind the message', function (): void {
        $raw = "Parameter verification failed.:\n{\"message\":\"Parameter verification failed.\\n\",\"errors\":{\"name\":\"invalid format - value does not look like a valid DNS name\\n\"},\"data\":null}\n";

        expect(FailureReason::clean($raw))
            ->toBe('Parameter verification failed: name: invalid format - value does not look like a valid DNS name');
    });

    it('reads the message out of a body Guzzle cut short', function (): void {
        $raw = "Proxmox could not do it: {\"data\":null,\"message\":\"unable to create VM 120 - no space left on device on storage 'lo (truncated...)";

        expect(FailureReason::clean($raw))
            ->toBe("Proxmox could not do it: unable to create VM 120 - no space left on device on storage 'lo");
    });

    it('keeps the token of a migration artifact URL out of it', function (): void {
        $token = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJ0ZW1wbGF0ZSI6eyJhY3Rpb24iOiJmZXRjaCJ9fQ.c2lnbmF0dXJl';
        $raw = "Anchor could not install this guest on pve2: error sending request for url (https://pve1.example.com:2115/api/v1/migrations/artifacts/0f0f?token={$token})";

        $clean = FailureReason::clean($raw);

        expect($clean)
            ->toBe('Anchor could not install this guest on pve2: error sending request for url (https://pve1.example.com:2115/api/v1/migrations/artifacts/0f0f)')
            ->not->toContain('token')
            ->not->toContain('eyJ');
    });

    it('keeps the punctuation after a URL it shortens', function (): void {
        expect(FailureReason::clean('fetching https://pve1.example.com/a?token=abc: connection refused.'))
            ->toBe('fetching https://pve1.example.com/a: connection refused.');
    });

    it('redacts a secret that is a key of a JSON body', function (): void {
        expect(FailureReason::redact('{"message":"refused","artifact_token":"abc\\"def","size":1}'))
            ->toBe('{"message":"refused","artifact_token":"[redacted]","size":1}');
    });

    it('removes other secrets', function (string $raw, string $expected): void {
        expect(FailureReason::clean($raw))->toBe($expected);
    })->with([
        'a bare JWT' => ['rejected eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJ4In0.c2ln for pve1', 'rejected [redacted] for pve1'],
        'a bearer token' => ['sent Authorization: Bearer abc.def.ghi', 'sent Authorization: Bearer [redacted]'],
        'a Proxmox API token' => ['PVEAPIToken=root@pam!anchor=4f3c-11 refused', 'PVEAPIToken [redacted] refused'],
        'a password' => ['qm set 100 --cipassword=hunter2 failed', 'qm set 100 --cipassword=[redacted] failed'],
        'a secret' => ['anchor_secret: s3cr3t, retrying', 'anchor_secret: [redacted], retrying'],
        'credentials in a URL' => ['fetching https://user:pass@example.com/disk.qcow2', 'fetching https://example.com/disk.qcow2'],
    ]);

    it('puts it on one line and caps it', function (): void {
        expect(FailureReason::clean("first line\n\n   second\tline  "))->toBe('first line second line');

        $long = FailureReason::clean(str_repeat('x', 1000));
        expect(mb_strlen($long))->toBe(FailureReason::MAX_LENGTH)
            ->and($long)->toEndWith('…');
    });

    it('has nothing to say for nothing', function (?string $raw): void {
        expect(FailureReason::clean($raw))->toBeNull();
    })->with([null, '', "  \n "]);

    it('leaves braces that are not JSON alone', function (): void {
        expect(FailureReason::clean('Error { kind: TimedOut }'))->toBe('Error { kind: TimedOut }');
    });
});

describe('causes', function (): void {
    it('names the causes seen on real nodes', function (string $message, FailureCause $cause): void {
        expect(FailureCause::classify($message))->toBe($cause);
    })->with([
        'missing config file' => ["Configuration file 'nodes/us-west/qemu-server/109.conf' does not exist", FailureCause::GuestMissing],
        'missing backup archive' => ["volume 'local:backup/vzdump-qemu-107-2026_12_18-11_17_51.vma.zst' does not exist", FailureCause::VolumeMissing],
        'storage full' => ['vma: restore failed - No space left on device', FailureCause::StorageFull],
        'locked by a backup' => ['Proxmox could not stop this guest: VM is locked (backup)', FailureCause::GuestLocked],
        'lock timeout' => ["can't lock file '/var/lock/qemu-server/lock-102.conf' - got timeout", FailureCause::GuestLocked],
        'identity mismatch' => ["backup belongs to another guest: its uid '5sxpizssat3rjtu6uc3p' differs from uid 'yv3qeg7n7j53ug27bknr' of the existing VM 103 - use 'allow-identity-mismatch' to overwrite the VM anyway", FailureCause::IdentityMismatch],
        'node unreachable' => ['cURL error 28: Connection timed out after 5000 milliseconds for https://anchor-pve1.example.com', FailureCause::NodeUnreachable],
        'connection refused' => ['cURL error 7: Failed to connect to pve1 port 2115: Connection refused', FailureCause::NodeUnreachable],
        'no agent' => ["Anchor isn't installed on pve1. Install it there and run the enrollment command from the node's Settings page.", FailureCause::NodeUnreachable],
        'stuck deployment' => ['Deployment timed out.', FailureCause::Timeout],
        'retries ran out' => ['App\Jobs\Server\StopVmJob has been attempted too many times.', FailureCause::Timeout],
        'image link broken' => ["The node couldn't download the image: download failed: exit code 8", FailureCause::ImageDownload],
        "image's server unreachable" => ["The node couldn't download the image: Connection refused", FailureCause::ImageDownload],
        'anything else' => ['qmrestore exited 2', FailureCause::Other],
    ]);

    it('says each one in a sentence that names nothing on the node', function (FailureCause $cause): void {
        expect($cause->summary())->toEndWith('.')
            ->not->toContain('{')
            ->not->toContain('http');
    })->with(FailureCause::cases());

    it('reads the stored cause, and classifies a message stored without one', function (): void {
        expect(FailureReason::cause('storage_full', 'anything'))->toBe(FailureCause::StorageFull)
            ->and(FailureReason::cause(null, 'VM is locked (backup)'))->toBe(FailureCause::GuestLocked)
            ->and(FailureReason::cause('no-longer-a-cause', null))->toBe(FailureCause::Other);
    });
});
