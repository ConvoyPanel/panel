<?php

namespace App\Services\Proxmox\Node;

use App\Exceptions\Proxmox\NextVMIDRetrievalException;
use App\Exceptions\Proxmox\RequestException;
use App\Services\Proxmox\ProxmoxClient;
use Exception;
use Illuminate\Support\Str;

class ProxmoxAllocationClient extends ProxmoxClient
{
    /**
     * @throws NextVMIDRetrievalException
     */
    public function getNextVMID(): int
    {
        try {
            $response = $this->getHttpClient()
                ->get('/api2/json/cluster/nextid')
                ->json();

            return (int) $this->getData($response);
        } catch (Exception $e) {
            throw new NextVMIDRetrievalException($e, $this->node);
        }
    }

    /**
     * @throws NextVMIDRetrievalException
     */
    public function isVMIDAvailable(int $vmid): bool
    {
        try {
            $this->getHttpClient()
                ->bodyFormat('query')
                ->get('/api2/json/cluster/nextid', [
                    'vmid' => $vmid,
                ]);

            return true;
        } catch (RequestException $e) {
            // Proxmox names the parameter whatever its words: up to 9.2 "VM 100 already exists",
            // from 9.3 "guest ID 100 is already in use".
            if (array_key_exists('vmid', $e->parameterErrors())
                || Str::contains($e->getMessage(), ['already exists', 'already in use'])) {
                return false;
            }

            throw new NextVMIDRetrievalException($e, $this->node);
        } catch (Exception $e) {
            throw new NextVMIDRetrievalException($e, $this->node);
        }
    }
}
