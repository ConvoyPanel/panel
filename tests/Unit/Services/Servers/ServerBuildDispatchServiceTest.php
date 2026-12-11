<?php

use Convoy\Data\Server\Deployments\ServerDeploymentData;
use Convoy\Jobs\Server\SendPowerCommandJob;
use Convoy\Jobs\Server\SyncBuildJob;
use Convoy\Jobs\Server\UpdatePasswordJob;
use Convoy\Models\Template;
use Convoy\Models\TemplateGroup;
use Convoy\Services\Servers\ServerBuildDispatchService;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\Bus;

function buildWithPasswordFrom(string $templateName, bool $startOnCompletion): void
{
    [$_, $_, $node, $server] = createServerModel();

    $group = TemplateGroup::create(['node_id' => $node->id, 'name' => 'Templates', 'hidden' => false]);
    $template = Template::create([
        'template_group_id' => $group->id,
        'name' => $templateName,
        'vmid' => 9000,
        'hidden' => false,
    ]);

    app(ServerBuildDispatchService::class)->build(ServerDeploymentData::from([
        'server' => $server,
        'template' => $template,
        'account_password' => 'Rt-Aa1!bcdefgh9',
        'should_create_server' => false,
        'start_on_completion' => $startOnCompletion,
    ]));
}

it('sets a Windows password before the first start', function () {
    Bus::fake();

    buildWithPasswordFrom('Windows Server 2022', startOnCompletion: true);

    Bus::assertChained([
        SyncBuildJob::class,
        UpdatePasswordJob::class,
        SendPowerCommandJob::class,
        CallQueuedClosure::class,
    ]);
});

it('leaves a Windows server off when it is not to be started', function () {
    Bus::fake();

    buildWithPasswordFrom('Windows Server 2022', startOnCompletion: false);

    Bus::assertChained([
        SyncBuildJob::class,
        UpdatePasswordJob::class,
        CallQueuedClosure::class,
    ]);
});
