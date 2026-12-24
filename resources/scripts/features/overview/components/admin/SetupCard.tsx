import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import { overviewQueries } from '@/features/overview/api.ts'
import type { AdminPermission } from '@/features/roles/types.ts'
import { skipMail } from '@/features/settings/api.ts'
import { cn } from '@/utils'
import { getApiErrorMessage } from '@/utils/http.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import {
    IconBox,
    IconCheck,
    IconDisc,
    IconMail,
    IconMinus,
    IconNetwork,
    IconServer,
} from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'
import { Link, type LinkProps } from '@tanstack/react-router'

import { queryClient } from '@/lib/query-client.ts'
import { TablerIcon } from '@/lib/tabler.ts'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { toast } from '@/components/ui/Toast'

type SetupData = App.Data.Admin.Overview.SetupData

interface Step {
    id: string
    icon: TablerIcon
    title: string
    action: string
    link: LinkProps
    /** What the page asks for. A role without it gets no button. */
    permission: AdminPermission
    isDone: boolean
    isSkipped?: boolean
    canSkip?: boolean
}

const stepsFor = (setup: SetupData): Step[] => [
    {
        id: 'node',
        icon: IconBox,
        title: t`Add a node`,
        action: t`Add node`,
        link: { to: '/admin/nodes/create' },
        permission: 'anchors.manage',
        isDone: setup.hasNode,
    },
    {
        id: 'addresses',
        icon: IconNetwork,
        title: t`Add IP addresses`,
        action: t`Add addresses`,
        link: { to: '/admin/ipam' },
        permission: 'address-block-groups.manage',
        isDone: setup.hasAddresses,
    },
    {
        id: 'image',
        icon: IconDisc,
        title: t`Add an image`,
        action: t`Add image`,
        link: { to: '/admin/images' },
        permission: 'image-groups.manage',
        isDone: setup.hasImage,
    },
    {
        id: 'mail',
        icon: IconMail,
        title: t`Set up mail`,
        action: t`Set up mail`,
        link: { to: '/admin/settings/mail' },
        permission: 'settings.manage',
        isDone: setup.hasMail,
        isSkipped: !setup.hasMail && setup.isMailSkipped,
        canSkip: true,
    },
    {
        id: 'server',
        icon: IconServer,
        title: t`Create a server`,
        action: t`Create server`,
        link: { to: '/admin/servers/create' },
        permission: 'servers.manage',
        isDone: setup.hasServer,
    },
]

const SkipButton = () => {
    const { mutate: skip, isPending } = useMutation({
        mutationFn: skipMail,
        onSuccess: () =>
            queryClient.invalidateQueries({ queryKey: overviewQueries.all() }),
        onError: e =>
            toast.add({
                title: getApiErrorMessage(e, t`Couldn't skip this step`),
                type: 'error',
            }),
    })

    return (
        <Button
            variant={'ghost'}
            size={'sm'}
            loading={isPending}
            onClick={() => skip()}
        >
            <Trans>Skip</Trans>
        </Button>
    )
}

const StepRow = ({ step }: { step: Step }) => {
    const { isDone, isSkipped } = step
    const isOver = isDone || isSkipped
    const Icon = isDone ? IconCheck : isSkipped ? IconMinus : step.icon
    const canOpen = useAdminPermission(step.permission)

    return (
        <li
            className={
                'flex min-h-12 min-w-0 items-center gap-3 py-2.5 pr-2.5 pl-3'
            }
        >
            <span
                aria-hidden
                className={cn(
                    'grid size-7 shrink-0 place-items-center rounded-[7px]',
                    isDone
                        ? 'bg-success-tint text-success-text'
                        : isSkipped
                          ? 'bg-hover text-muted-foreground'
                          : 'bg-info-tint text-info-text'
                )}
            >
                <Icon className={'size-[15px]'} stroke={2} />
            </span>
            <span
                className={cn(
                    'min-w-0 flex-1',
                    isOver
                        ? 'text-muted-foreground'
                        : 'text-foreground font-medium'
                )}
            >
                {step.title}
                {isDone && (
                    <span className={'sr-only'}>
                        {' '}
                        <Trans>Done</Trans>
                    </span>
                )}
            </span>
            {isSkipped && (
                <span className={'text-muted-foreground pr-1.5'}>
                    <Trans>Skipped</Trans>
                </span>
            )}
            {!isOver && canOpen && (
                <span className={'flex shrink-0 items-center gap-1'}>
                    {step.canSkip && <SkipButton />}
                    <Button asChild variant={'outline'} size={'sm'}>
                        <Link {...step.link}>{step.action}</Link>
                    </Button>
                </span>
            )}
        </li>
    )
}

/** What a new panel needs before its first server, in that order. */
const SetupCard = ({ setup }: { setup: SetupData }) => {
    const steps = stepsFor(setup)
    const total = steps.length
    const done = steps.filter(step => step.isDone || step.isSkipped).length

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Finish setup</Trans>
                </CardTitle>
                <CardAction>
                    <Trans>
                        {done} of {total}
                    </Trans>
                </CardAction>
            </CardHeader>
            <CardContent variant={'rows'} as={'ul'} role={'list'}>
                {steps.map(step => (
                    <StepRow key={step.id} step={step} />
                ))}
            </CardContent>
        </Card>
    )
}

export default SetupCard
