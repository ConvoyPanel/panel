interface PowerReading {
    powerState: string
    pendingPowerAction?: {
        command: string
        requestedAt: string
        waitedSeconds: number
    } | null
    lastPowerAction?: {
        command: string
        requestedAt: string
        ok: boolean
        timedOut: boolean
    } | null
}

const starts = new Set(['start', 'restart', 'reset', 'resume'])

/** The commands that ask the guest to shut down, and wait for it. */
const waits = new Set(['shutdown', 'restart'])

/** Seconds a shutdown may take before the page says how long it has taken. */
const LONG_WAIT_SECONDS = 30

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
            waitedSeconds: 0,
        },
        lastPowerAction: null,
    }
}

/**
 * Whether a command that is in flight waits for the guest to shut down. Force
 * off and Force restart are taken then; every other command has to wait.
 */
export const isWaitingCommand = (command: string | undefined) =>
    !!command && waits.has(command)

/** Whether the guest has been shutting down for long enough to say so. */
export const isLongWait = (reading: PowerReading | undefined) =>
    reading?.powerState === 'running' &&
    isWaitingCommand(reading.pendingPowerAction?.command) &&
    (reading.pendingPowerAction?.waitedSeconds ?? 0) >= LONG_WAIT_SECONDS

/**
 * Whether the guest is on its way up: started, or shutting down for a restart.
 * Not anymore once the shutdown takes long. The guest still runs then, and its
 * screen may say what it waits for.
 */
export const isStarting = (reading: PowerReading) =>
    starts.has(reading.pendingPowerAction?.command ?? '') &&
    !isLongWait(reading)

/** Whether the panel has started it within the last 30 seconds or so. */
export const hasJustStarted = (reading: PowerReading) =>
    !!reading.lastPowerAction?.ok && starts.has(reading.lastPowerAction.command)

/**
 * Whether there is still a shutdown to force. A server that has restarted by
 * the time someone confirms Force restart isn't restarted once more. One that
 * ran out of its five minutes may still be shutting down, long after the
 * panel has forgotten that outcome.
 */
export const canForce = (reading: PowerReading | undefined) =>
    reading?.powerState === 'running' &&
    (isWaitingCommand(reading.pendingPowerAction?.command) ||
        reading.lastPowerAction?.timedOut !== false)
