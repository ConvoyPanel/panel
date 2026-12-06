import {
    createEnrollmentKey,
    updateEnrollmentKeyTags,
} from '@/features/anchors/api'
import EnrollmentPanel from '@/features/anchors/components/EnrollmentPanel.tsx'
import { nodeQueries, tagsSchema, useNodeTags } from '@/features/nodes/api.ts'
import NodeStatusIndicator from '@/features/nodes/components/NodeStatusIndicator.tsx'
import { connectionErrorCopy } from '@/features/nodes/connection-errors.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { IconArrowRight, IconServer } from '@tabler/icons-react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { Link, createLazyFileRoute } from '@tanstack/react-router'
import { useEffect, useRef, useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { queryClient } from '@/lib/query-client.ts'
import { mapConnectionErrorType } from '@/lib/transformers/node.ts'

import { buttonVariants } from '@/components/ui/Button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { Form } from '@/components/ui/Form'
import FormToolbar from '@/components/ui/FormToolbar'
import { TagsForm } from '@/components/ui/Forms'
import { StatLabel } from '@/components/ui/Typography'

export const Route = createLazyFileRoute('/_app/admin/_dashboard/nodes/create')(
    { component: EnrollNodePage }
)

const tagsFormSchema = z.object({ tags: tagsSchema })

const sameTags = (a: string[], b: string[]) =>
    a.length === b.length && a.every((tag, i) => tag === b[i])

/**
 * Adding a node: run one command on the host.
 *
 * The command enrolls the host with a single-use key. The agent reports the
 * hardware and creates the Proxmox API token, and the panel creates the node
 * from that. Tags are optional and saved on the key, so the command does not
 * change when they are edited.
 */
function EnrollNodePage() {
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
        <div className={'mx-auto w-full max-w-3xl'}>
            <FormToolbar
                title={'Enroll a node'}
                actions={
                    <Link
                        to={'/admin/nodes'}
                        className={buttonVariants({ variant: 'ghost' })}
                    >
                        Cancel
                    </Link>
                }
            />

            <div className={'space-y-4 pt-4'}>
                <Card>
                    <CardHeader>
                        <CardTitle>Install command</CardTitle>
                        <StatLabel>Run as root on the Proxmox host.</StatLabel>
                    </CardHeader>
                    <EnrollmentPanel
                        subject={issuedAt}
                        done={node !== undefined}
                        issueToken={async () => {
                            const key = await createEnrollmentKey({
                                name: `Node enrollment ${new Date().toLocaleString()}`,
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
                                token: key.token as string,
                                command: key.command as string,
                                expiresAt: key.expiresAt as string,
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
                        <CardTitle>Tags</CardTitle>
                        <StatLabel>
                            Optional. Added to the node when it enrolls.
                        </StatLabel>
                    </CardHeader>
                    <CardContent>
                        <Form {...form}>
                            <TagsForm
                                name={'tags'}
                                placeholder={'fra, nvme'}
                                suggestions={suggestions}
                                disabled={node !== undefined}
                                description={
                                    saveTags.isError ? (
                                        <span className={'text-destructive'}>
                                            {getApiErrorMessage(
                                                saveTags.error,
                                                'Could not save the tags.'
                                            )}
                                        </span>
                                    ) : undefined
                                }
                            />
                        </Form>
                    </CardContent>
                </Card>

                {node && (
                    <Card>
                        <CardContent
                            className={
                                'flex flex-wrap items-center justify-between gap-3 py-4'
                            }
                        >
                            <div className={'flex min-w-0 items-center gap-3'}>
                                <IconServer
                                    className={
                                        'text-muted-foreground size-5 shrink-0'
                                    }
                                />
                                <div className={'min-w-0'}>
                                    <div className={'font-medium'}>
                                        {node.displayName}
                                    </div>
                                    <div
                                        className={
                                            'text-muted-foreground truncate text-sm'
                                        }
                                    >
                                        {node.status === 'unreachable'
                                            ? connectionErrorCopy(
                                                  mapConnectionErrorType(
                                                      node.statusCode ?? ''
                                                  )
                                              ).title
                                            : `${node.fqdn}:${node.port}`}
                                    </div>
                                </div>
                                <NodeStatusIndicator node={node} />
                            </div>
                            <Link
                                to={
                                    node.status === 'unreachable'
                                        ? '/admin/nodes/$nodeId/settings'
                                        : '/admin/nodes/$nodeId'
                                }
                                params={{ nodeId: String(node.id) }}
                                className={buttonVariants({
                                    variant: 'default',
                                })}
                            >
                                {node.status === 'unreachable'
                                    ? 'Open settings'
                                    : 'Open node'}
                                <IconArrowRight className={'size-4'} />
                            </Link>
                        </CardContent>
                    </Card>
                )}
            </div>
        </div>
    )
}
