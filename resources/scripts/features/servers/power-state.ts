interface PowerReading {
    powerState: string
    pendingPowerAction?: { command: string; requestedAt: string } | null
    lastPowerAction?: {
        command: string
        requestedAt: string
        ok: boolean
    } | null
}

const starts = new Set(['start', 'restart', 'reset', 'resume'])

/**
 * Proxmox finishes a start or a restart before it reports the guest as running,
 * so for a second or two the reading says stopped with nothing in flight. It
 * looked like a restart that failed, with a Start button to press. The action
 * stays in flight until the guest runs; the panel forgets a finished action
 * after 30 seconds, and then stopped is what it is.
 */
export const settlePowerAction = <T extends PowerReading>(reading: T): T => {
    const last = reading.lastPowerAction

    if (
        reading.powerState !== 'stopped' ||
        reading.pendingPowerAction ||
        !last?.ok ||
        !starts.has(last.command)
    ) {
        return reading
    }

    return {
        ...reading,
        pendingPowerAction: {
            command: last.command,
            requestedAt: last.requestedAt,
        },
        lastPowerAction: null,
    }
}
