import {
    ConnectionErrorType,
    ConnectionResult,
    Node,
    NodeStatus,
} from '@/types/node.ts'

export const rawDataToNode = (data: any): Node => data as Node

export const mapConnectionErrorType = (
    errorCode: string
): ConnectionErrorType => {
    switch (errorCode) {
        case 'tls_error':
            return ConnectionErrorType.TlsError
        case 'certificate_expired':
            return ConnectionErrorType.CertificateExpired
        case 'connection_refused':
            return ConnectionErrorType.ConnectionRefused
        case 'no_ipv6':
            return ConnectionErrorType.NoIpv6
        case 'timeout':
            return ConnectionErrorType.Timeout
        case 'dns_error':
            return ConnectionErrorType.DnsError
        case 'token_invalid':
            return ConnectionErrorType.TokenInvalid
        case 'anchor_token_rejected':
            return ConnectionErrorType.AnchorTokenRejected
        case 'token_missing_permissions':
            return ConnectionErrorType.TokenMissingPermissions
        case 'agent_unavailable':
            return ConnectionErrorType.AgentUnavailable
        case 'clock_skew':
            return ConnectionErrorType.ClockSkew
        case 'proxmox_unreachable':
            return ConnectionErrorType.ProxmoxUnreachable
        default:
            return ConnectionErrorType.Other
    }
}

export const rawDataToNodeStatus = (data: any): NodeStatus => ({
    kernel: {
        build: data.kernel.build,
        release: data.kernel.release,
        os: data.kernel.os,
        architecture: data.kernel.architecture,
    },
    cpu: {
        socketCount: data.cpu.socketCount,
        coreCount: data.cpu.coreCount,
        cpuCount: data.cpu.cpuCount,
        model: data.cpu.model,
        flags: data.cpu.flags,
    },
    cpuUsage: data.cpuUsage,
    loadAverage: data.loadAverage,
    memory: {
        used: data.memory.used,
        free: data.memory.free,
        total: data.memory.total,
        available: data.memory.available,
    },
    swap: {
        used: data.swap.used,
        free: data.swap.free,
        total: data.swap.total,
        available: data.swap.available,
    },
    rootFilesystem: data.rootFilesystem,
    boot: data.boot,
    pveVersion: data.pveVersion,
    uptimeSeconds: data.uptimeSeconds,
})

export const rawDataToConnectionResult = (data: any): ConnectionResult => {
    return {
        success: data.success,
        errorMessage: data.errorMessage || null,
        errorCode: data.errorCode
            ? mapConnectionErrorType(data.errorCode)
            : null,
        data: data.data ? rawDataToNodeStatus(data.data) : null,
    }
}
