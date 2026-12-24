<?php

namespace App\Exceptions\Proxmox;

use App\Exceptions\HasErrorCode;
use App\Models\Node;
use Illuminate\Http\Client\ConnectionException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

class NextVMIDRetrievalException extends ServiceUnavailableHttpException implements HasErrorCode
{
    private bool $isUnreachable;

    public function __construct(?Throwable $previous = null, ?Node $node = null)
    {
        $this->isUnreachable = $previous instanceof ConnectionException
            || ($previous instanceof RequestException && $previous->isAgentFailure());

        parent::__construct(null, match (true) {
            $node === null => __('Unable to retrieve the next VMID from Proxmox.'),
            // A VMID is the first thing a new server needs, so this is where a node that is down shows.
            $this->isUnreachable => __(":node isn't answering. Choose another node, or try again later.", ['node' => $node->display_name]),
            default => __("Proxmox on :node didn't say which VMIDs are free. Check Proxmox on the node.", ['node' => $node->display_name]),
        }, $previous);
    }

    public function errorCode(): string
    {
        return $this->isUnreachable ? 'node_unreachable' : 'next_vmid_retrieval_failed';
    }
}
