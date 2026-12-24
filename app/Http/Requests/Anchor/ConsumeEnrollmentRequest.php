<?php

namespace App\Http\Requests\Anchor;

use App\Enums\Anchor\AnchorMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rules\Enum;

class ConsumeEnrollmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:255'],

            /*
             * Absent on the targeted path, where the mode is already recorded
             * against the Anchor and the agent is told what it is. Required to
             * self-register, because there is nothing yet to disagree with.
             */
            'mode' => ['sometimes', new Enum(AnchorMode::class)],

            /*
             * The machine's self-description. Every field is optional: an older
             * agent gathers less, and refusing enrollment over a fact nobody
             * schedules against would be a poor trade. What is *validated* is
             * the shape, so that a garbage report cannot be stored as though it
             * were evidence.
             *
             * Nothing here may grant privilege. Tags come from the key, and
             * everything else an operator decides is edited on the node.
             */
            'report' => ['sometimes', 'array'],
            'report.hostname' => ['sometimes', 'nullable', 'string', 'max:255'],
            // `hostname -f`, from a host that has a domain.
            'report.fqdn' => ['sometimes', 'nullable', 'string', 'max:255'],
            'report.pve_node_name' => ['sometimes', 'nullable', 'string', 'max:191'],
            'report.pve_version' => ['sometimes', 'nullable', 'string', 'max:64'],
            'report.cluster_name' => ['sometimes', 'nullable', 'string', 'max:191'],
            'report.cluster_ca_fingerprint' => ['sometimes', 'nullable', 'string', 'max:191'],
            'report.cpu' => ['sometimes', 'nullable', 'array'],
            'report.cpu.sockets' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1024'],
            'report.cpu.cores' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:8192'],
            'report.cpu.threads' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:16384'],
            'report.memory_bytes' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'report.addresses' => ['sometimes', 'nullable', 'array', 'max:32'],
            'report.addresses.*' => ['string', 'ip'],
            'report.version' => ['sometimes', 'nullable', 'string', 'max:64'],
            'report.protocol' => ['sometimes', 'nullable', 'array'],
            'report.protocol.min' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'report.protocol.max' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'report.capabilities' => ['sometimes', 'nullable', 'array', 'max:32'],
            'report.capabilities.*' => ['string', 'max:191'],

            /*
             * The cluster CA that signs the host's certificate, which the agent
             * serves. Agents only; kept out of the stored report.
             */
            'report.proxmox_ca' => ['sometimes', 'nullable', 'string', 'max:65536'],
        ];
    }

    public function proxmoxCa(): ?string
    {
        $ca = $this->validated()['report']['proxmox_ca'] ?? null;

        // Input trimming takes the PEM's final newline; a PEM file ends in one.
        return is_string($ca) && str_contains($ca, '-----BEGIN CERTIFICATE-----') ? trim($ca)."\n" : null;
    }

    /** Defaults to an agent: the mode that has to be installed on a host to be useful. */
    public function mode(): AnchorMode
    {
        return $this->enum('mode', AnchorMode::class) ?? AnchorMode::AGENT;
    }

    /**
     * The validated report, plus what only the panel can observe.
     *
     * The source address is recorded because it is the one reachability claim
     * the machine cannot overstate -- it is where the request actually came
     * from. It is one of the addresses tried for the agent.
     *
     * `proxmox_token` is dropped as well as the CA: a build from before the
     * agent carried the panel's Proxmox calls sends its API token there, and a
     * secret must never be stored as evidence.
     *
     * @return array<string, mixed>
     */
    public function report(): array
    {
        /** @var array<string, mixed> $report */
        $report = Arr::except($this->validated()['report'] ?? [], ['proxmox_token', 'proxmox_ca']);

        return [
            ...$report,
            'observed_source_ip' => $this->ip(),
            'observed_at' => now()->toIso8601String(),
        ];
    }
}
