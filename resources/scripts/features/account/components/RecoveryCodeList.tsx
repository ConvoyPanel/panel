import useClipboard from '@/hooks/use-clipboard.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconCopy, IconDownload } from '@tabler/icons-react'

import { Button } from '@/components/ui/Button'

interface Props {
    codes: string[]
}

/**
 * The codes and the ways to take them along. One to a line and in the mono font,
 * where l, I, 1, 0 and O differ, since some people copy them onto paper.
 */
const RecoveryCodeList = ({ codes }: Props) => {
    const { t } = useLingui()
    const { copy } = useClipboard({
        successMessage: t`Copied recovery codes to clipboard`,
    })
    const text = codes.join('\n')

    const download = () => {
        const url = URL.createObjectURL(
            new Blob([`${text}\n`], { type: 'text/plain' })
        )
        const link = document.createElement('a')
        link.href = url
        link.download = 'convoy-recovery-codes.txt'
        link.click()
        URL.revokeObjectURL(url)
    }

    return (
        <div className={'space-y-3'}>
            <ul
                className={
                    'bg-tray rounded-card shadow-tray text-foreground space-y-1.5 p-4 text-center font-mono text-sm'
                }
            >
                {codes.map(code => (
                    <li key={code} className={'whitespace-nowrap select-all'}>
                        {code}
                    </li>
                ))}
            </ul>
            <div className={'grid grid-cols-2 gap-2'}>
                <Button
                    variant={'outline'}
                    icon={<IconCopy />}
                    onClick={() => copy(text)}
                >
                    <Trans>Copy</Trans>
                </Button>
                <Button
                    variant={'outline'}
                    icon={<IconDownload />}
                    onClick={download}
                >
                    <Trans>Download</Trans>
                </Button>
            </div>
        </div>
    )
}

export default RecoveryCodeList
