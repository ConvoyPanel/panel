<?php

namespace App\Exceptions\Http\Node;

use App\Exceptions\HasErrorCode;
use App\Services\Nodes\NodeChangePause;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** {@see NodeChangePause} */
class NodeChangesPausedException extends HttpException implements HasErrorCode
{
    public function __construct(bool $isForAdmin = true)
    {
        parent::__construct(Response::HTTP_CONFLICT, $isForAdmin
            ? __('Changes to nodes are paused since a backup of the panel was restored. Compare the servers and press Continue first.')
            : __('Changes to servers are paused right now. Try again later.'));
    }

    public function errorCode(): string
    {
        return 'node_changes_paused';
    }
}
