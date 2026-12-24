import { cn } from '@/utils'
import { evaluatePassword } from '@/utils/password.ts'
import { Trans } from '@lingui/react/macro'
import { IconCheck, IconPointFilled, IconX } from '@tabler/icons-react'
import { useMemo } from 'react'

interface Props {
    password: string
}

const Indicator = ({
    criterion,
    isFulfilled,
    isEmpty,
}: {
    criterion: string
    isFulfilled: boolean
    isEmpty: boolean
}) => {
    // An empty box hasn't failed anything yet, so its rules are only listed.
    const Icon = isEmpty ? IconPointFilled : isFulfilled ? IconCheck : IconX

    return (
        <div className={'flex items-center'}>
            <Icon
                className={cn(
                    'mr-2 size-4 shrink-0',
                    isEmpty
                        ? 'text-faint'
                        : isFulfilled
                          ? 'text-success-text'
                          : 'text-danger-text'
                )}
            />
            <span>{criterion}</span>
        </div>
    )
}

const PasswordStrengthIndicator = ({ password }: Props) => {
    const criteria = useMemo(() => evaluatePassword(password), [password])

    return (
        <div className={'text-hint space-y-2'}>
            <ul>
                {criteria.map(({ label, isFulfilled }) => (
                    <li key={label}>
                        <Indicator
                            criterion={label}
                            isFulfilled={isFulfilled}
                            isEmpty={password === ''}
                        />
                    </li>
                ))}
            </ul>
            <p className={'text-muted-foreground'}>
                <Trans>
                    Numbers and symbols aren't required. Passwords that have
                    appeared in a data leak aren't allowed.
                </Trans>
            </p>
        </div>
    )
}

export default PasswordStrengthIndicator
