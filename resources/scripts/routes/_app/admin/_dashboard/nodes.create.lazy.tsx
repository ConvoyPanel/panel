import {
    createEnrollmentKey,
    updateEnrollmentKeyTags,
} from '@/features/anchors/api'
import EnrollmentPanel from '@/features/anchors/components/EnrollmentPanel.tsx'
import InstallAnchorCard from '@/features/anchors/components/InstallAnchorCard.tsx'
import { nodeQueries, tagsSchema, useNodeTags } from '@/features/nodes/api.ts'
import NodeMark from '@/features/nodes/components/NodeMark.tsx'
import NodeStatusIndicator from '@/features/nodes/components/NodeStatusIndicator.tsx'
import { connectionErrorCopy } from '@/features/nodes/connection-errors.ts'
import type { Node } from '@/types/node.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconArrowRight } from '@tabler/icons-react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { Link, createLazyFileRoute } from '@tanstack/react-router'
import { format } from 'date-fns'
import { useEffect, useRef, useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { queryClient } from '@/lib/query-client.ts'
import { mapConnectionErrorType } from '@/lib/transformers/node.ts'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { Form } from '@/components/ui/Form'
import { TagsForm } from '@/components/ui/Forms'
import { Heading } from '@/components/ui/Typography'

const tagsFormSchema = z.object({ tags: tagsSchema })

// In any order: the server sends them back sorted.
const sameTags = (a: string[], b: string[]) =>
    a.length === b.length && a.every(tag => b.includes(tag))

/**
 * The node the command created: its glyph, name and address, its status dot,
 * and the way in (Enrolled board). An unreachable node opens its settings
 * instead, where the connection is fixed.
 */
const EnrolledNode = ({ node }: { node: Node }) => {
    const { t } = useLingui()
    const card = useRef<HTMLDivElement>(null)
    const unreachable = node.status === 'unreachable'

    // It turns up below a command the person has gone off to run elsewhere.
    useEffect(() => {
        card.current?.scrollIntoView({ block: 'nearest' })
    }, [])

    return (
        <Card
            ref={card}
            className={
                'animate-in fade-in-0 scroll-mb-20 duration-300 motion-reduce:animate-none'
            }
        >
            <CardContent
                variant={'flush'}
                className={
                    'flex flex-wrap items-center justify-between gap-x-4 gap-y-2.5 py-2.5 pr-2.5 pl-3'
                }
            >
                <span className={'flex min-w-0 items-center gap-3'}>
                    <NodeMark size={'lg'} />
                    <span className={'flex min-w-0 flex-col'}>
                        <span
                            className={'text-foreground truncate font-medium'}
                        >
                            {node.displayName}
                        </span>
                        <span
                            className={
                                'text-hint text-muted-foreground truncate tabular-nums'
                            }
                        >
                            {unreachable
                                ? connectionErrorCopy(
                                      mapConnectionErrorType(
                                          node.statusCode ?? ''
                                      )
                                  ).title
                                : node.fqdn}
                        </span>
                    </span>
                    <span className={'text-hint text-muted-foreground'}>
                        <NodeStatusIndicator node={node} />
                    </span>
                </span>
                <Button asChild>
                    <Link
                        to={
                            unreachable
                                ? '/admin/nodes/$nodeId/settings'
                                : '/admin/nodes/$nodeId'
                        }
                        params={{ nodeId: String(node.id) }}
                    >
                        {unreachable ? t`Open settings` : t`Open node`}
                        <IconArrowRight className={'size-[15px]'} />
                    </Link>
                </Button>
            </CardContent>
        </Card>
    )
}

/**
 * Adding a node: install Anchor on the host, then run one command.
 *
 * The command enrolls the host with a single-use key. The agent reports the
 * hardware and creates the Proxmox API token, and the panel creates the node
 * from that. Tags are optional and saved on the key, so the command does not
 * change when they are edited.
 */
const EnrollNodePage = () => {
    const { t } = useLingui()
    // Issued once per visit, when the panel below mounts.
    const [issuedAt] = useState(() => new Date().toISOString())
    const [keyId, setKeyId] = useState<number | null>(null)
    const savedTags = useRef<string[]>([])

    const { data: suggestions } = useNodeTags()
    const form = useForm<z.infer<typeof tagsFormSchema>>({
        resolver: zodResolver(tagsFormSchema),
        defaultValues: { tags: [] },
    })
    const tags = form.watch('tags')

    const { data: nodes } = useQuery({
        ...nodeQueries.list({
            filters: { agent_enrollment_key_id: keyId ?? undefined },
        }),
        enabled: keyId !== null,
    })
    const node = keyId !== null ? nodes?.items[0] : undefined

    const saveTags = useMutation({
        mutationFn: (next: string[]) =>
            updateEnrollmentKeyTags(keyId as number, next),
        onSuccess: key => {
            savedTags.current = key.tags
        },
    })

    // Tags typed before the key exists go out with it; later edits are saved
    // onto it one at a time.
    useEffect(() => {
        if (keyId === null || node || saveTags.isPending) return
        if (sameTags(tags, savedTags.current)) return
        if (!tagsFormSchema.safeParse({ tags }).success) return

        saveTags.mutate(tags)
    }, [keyId, node, tags, saveTags])

    return (
        <div className={'mx-auto flex w-full max-w-180 flex-col gap-5'}>
            <div className={'flex flex-col gap-1'}>
                <Heading>
                    <Trans>Enroll a node</Trans>
                </Heading>
                <p className={'text-muted-foreground text-sm'}>
                    <Trans>Run both as root on the Proxmox host.</Trans>
                </p>
            </div>

            <InstallAnchorCard />

            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>Enroll the node</Trans>
                    </CardTitle>
                </CardHeader>
                <EnrollmentPanel
                    subject={issuedAt}
                    done={node !== undefined}
                    issueToken={async () => {
                        // Saved with the key, so not in the admin's own date format.
                        const time = format(new Date(), 'yyyy-MM-dd HH:mm')
                        const key = await createEnrollmentKey({
                            name: t`Node enrollment ${time}`,
                            mode: 'agent',
                            maxUses: '1',
                            expiresInMinutes: '15',
                            tags: form.getValues('tags'),
                        })

                        savedTags.current = key.tags
                        setKeyId(key.id)

                        // The panel wants the command and a countdown; a key
                        // hands back both under the same names.
                        return {
                            command: key.command as string,
                            expiresAt: key.expiresAt as string,
                            checkPanelKey: key.checkPanelKey === true,
                        }
                    }}
                    refresh={() =>
                        queryClient.invalidateQueries({
                            queryKey: nodeQueries.lists(),
                        })
                    }
                />
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>Tags</Trans>
                    </CardTitle>
                    <CardAction>
                        <Trans>Optional</Trans>
                    </CardAction>
                </CardHeader>
                <CardContent variant={'field'}>
                    <Form {...form}>
                        <TagsForm
                            name={'tags'}
                            aria-label={t`Tags`}
                            placeholder={'fra, nvme'}
                            suggestions={suggestions}
                            disabled={node !== undefined}
                            description={
                                saveTags.isError ? (
                                    <span className={'text-danger-text'}>
                                        {getApiErrorMessage(
                                            saveTags.error,
                                            t`Couldn't save the tags.`
                                        )}
                                    </span>
                                ) : undefined
                            }
                        />
                    </Form>
                </CardContent>
            </Card>

            {node && <EnrolledNode node={node} />}

            <div className={'flex justify-end'}>
                <Button asChild variant={'ghost'}>
                    <Link to={'/admin/nodes'}>
                        {node ? t`Done` : t`Cancel`}
                    </Link>
                </Button>
            </div>
        </div>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/nodes/create')(
    { component: EnrollNodePage }
)
