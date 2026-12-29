<?php

namespace App\Services\Proxmox\Server;

use App\Data\Server\Proxmox\Activity\TaskData;
use App\Data\Server\Proxmox\Activity\TaskLogData;
use App\Exceptions\Proxmox\RequestException;
use App\Services\Proxmox\ProxmoxClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;

class ProxmoxActivityClient extends ProxmoxClient
{
    /**
     * @param  string  $source  `archive` for finished tasks, `active` for running ones, or `all`
     * @return Collection<int, TaskData>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getTasks(int $startAt = 0, int $limitRows = 500, string $source = 'archive'): Collection
    {
        $response = $this->getHttpClientWithParams()
            ->get(
                '/api2/json/nodes/{node}/tasks',
                [
                    'vmid' => $this->getServer()->vmid,
                    'start' => $startAt,
                    'limit' => $limitRows,
                    'source' => $source,
                ]
            )
            ->json();

        return collect($this->getData($response))->map(
            fn (array $task): TaskData => TaskData::fromRaw($task)
        );
    }

    /**
     * The node's own tasks of one type that began since then, running ones included.
     *
     * @return Collection<int, TaskData>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getNodeTasks(string $type, CarbonImmutable $since): Collection
    {
        $response = $this->getHttpClientWithParams()
            ->get('/api2/json/nodes/{node}/tasks', [
                'typefilter' => $type,
                'since' => $since->getTimestamp(),
                'source' => 'all',
                'limit' => 1000,
            ])
            ->json();

        return collect($this->getData($response))->map(
            fn (array $task): TaskData => TaskData::fromRaw($task)
        );
    }

    /**
     * The tasks of one type that the node lists as running, whichever guest they are about.
     *
     * @return Collection<int, TaskData>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getActiveNodeTasks(string $type): Collection
    {
        $response = $this->getHttpClientWithParams()
            ->get('/api2/json/nodes/{node}/tasks', ['source' => 'active', 'typefilter' => $type])
            ->json();

        return collect($this->getData($response))->map(
            fn (array $task): TaskData => TaskData::fromRaw($task)
        );
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getStatus(string $upid): TaskData
    {
        $response = $this->getHttpClientWithParams([
            'task' => $upid,
        ])
            ->get('/api2/json/nodes/{node}/tasks/{task}/status')
            ->json();

        return TaskData::fromRaw($this->getData($response));
    }

    /**
     * @return Collection<int, TaskLogData>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getLogsByTask(string $upid, int $startAt = 0, int $limitLinesTo = 100): Collection
    {
        $response = $this->getHttpClientWithParams([
            'task' => $upid,
        ])
            ->get('/api2/json/nodes/{node}/tasks/{task}/log', [
                'start' => $startAt,
                'limit' => $limitLinesTo,
            ])
            ->json();

        return collect($this->getData($response))->map(
            fn (array $log): TaskLogData => TaskLogData::fromRaw($log)
        );
    }

    /**
     * Stops a running task
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function stop(string $upid): void
    {
        $this->getHttpClientWithParams([
            'task' => $upid,
        ])
            ->delete('/api2/json/nodes/{node}/tasks/{task}')
            ->json();
    }
}
