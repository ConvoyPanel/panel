import { cn } from '@/utils'
import { useLingui } from '@lingui/react/macro'

import { CopyButton } from '@/components/ui/CopyValue.tsx'

/** Characters that fit on a phone's line. A longer word, such as a token, is broken. */
const LONGEST_WORD = 28

interface Props {
    command: string
    /** Names it in the copy button's label: `Copy {label}`. */
    label?: string
    className?: string
}

/**
 * One or more commands to paste into a shell: read-only, wrapped rather than cut off,
 * with a copy button 4px inside its top and right edges.
 */
const CommandBlock = ({ command, label, className }: Props) => {
    const { t } = useLingui()

    return (
        <div
            className={cn(
                'rounded-control bg-field-off flex items-start gap-2 p-1 pl-3 shadow-[inset_0_0_0_1px_var(--hairline)]',
                className
            )}
        >
            <code
                className={
                    'text-hint text-foreground min-w-0 flex-1 py-1 font-mono wrap-anywhere whitespace-pre-wrap'
                }
            >
                {command.split(/(\s+)/).map((word, index) =>
                    word.trim() !== '' && word.length <= LONGEST_WORD ? (
                        <span key={index} className={'whitespace-nowrap'}>
                            {word}
                        </span>
                    ) : (
                        word
                    )
                )}
            </code>
            <CopyButton value={command} label={label ?? t`command`} />
        </div>
    )
}

export default CommandBlock
