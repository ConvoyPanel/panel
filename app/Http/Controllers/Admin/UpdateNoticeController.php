<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Admin\UpdateNoticeKind;
use App\Http\Requests\Admin\DismissUpdateNoticeRequest;
use App\Services\Admin\UpdateNoticeService;
use Illuminate\Http\Request;

/** The dashboard's update notices, less the ones the signed-in admin dismissed. */
class UpdateNoticeController
{
    public function __construct(private UpdateNoticeService $notices) {}

    public function index(Request $request)
    {
        return ['data' => $this->notices->for($request->user())];
    }

    public function dismiss(DismissUpdateNoticeRequest $request)
    {
        $this->notices->dismiss(
            $request->user(),
            $request->enum('kind', UpdateNoticeKind::class),
            $request->string('version')->toString(),
            array_map(intval(...), $request->array('nodes')),
        );

        return response()->noContent();
    }
}
