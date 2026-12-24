import { DeploymentStep } from '@/features/servers/types'
import { Trans } from '@lingui/react/macro'
import { ReactNode } from 'react'

interface Props {
    step?: DeploymentStep
    /** Follows the reason in the same sentence run, such as what to do next. */
    children?: ReactNode
}

/**
 * Why a step failed, for an alert's description: the sentence anyone may
 * read, then, for staff, what Proxmox or Anchor said. What Convoy itself
 * refused has only the one reason.
 */
const StepFailure = ({ step, children }: Props) => {
    const refusal = step?.errorCode === 'refused' ? step.errorMessage : null

    return (
        <>
            <p>
                {refusal ?? step?.errorReason ?? (
                    <Trans>The node reported an error.</Trans>
                )}
                {children && <> {children}</>}
            </p>
            {step?.errorMessage && refusal === null && (
                <p className={'font-mono text-xs break-words opacity-80'}>
                    {step.errorMessage}
                </p>
            )}
        </>
    )
}

export default StepFailure
