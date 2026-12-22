import {
    nameserverQueries,
    updateNameservers,
    useNameservers,
} from '@/features/servers/networking/api.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconPlus, IconTrash } from '@tabler/icons-react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { AxiosError } from 'axios'
import { useEffect, useMemo, useState } from 'react'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardContent,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { CollectionErrorState } from '@/components/ui/EmptyStates'
import { Input } from '@/components/ui/Input'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

const errorMessage = (e: unknown, fallback: string): string =>
    e instanceof AxiosError && e.response?.data?.message
        ? e.response.data.message
        : fallback

/** What the API takes, and as many as a resolver reads. */
const MAX_NAMESERVERS = 3

interface Props {
    uuid: string
}

const NameserversCard = ({ uuid }: Props) => {
    const { t } = useLingui()
    const queryClient = useQueryClient()
    const {
        data: nameservers,
        isLoading,
        isError,
        refetch,
    } = useNameservers(uuid)

    const [values, setValues] = useState<string[]>([])

    useEffect(() => {
        if (nameservers) setValues(nameservers)
    }, [nameservers])

    const dirty = useMemo(
        () =>
            nameservers
                ? JSON.stringify(values) !== JSON.stringify(nameservers)
                : false,
        [values, nameservers]
    )

    const canSave = values.every(v => v.trim().length > 0)

    const { mutate: save, isPending } = useMutation({
        mutationFn: () =>
            updateNameservers(
                uuid,
                values.map(v => v.trim()).filter(v => v.length > 0)
            ),
        onSuccess: () => {
            queryClient.invalidateQueries({
                queryKey: nameserverQueries.all(uuid),
            })
            toast.add({
                title: t`Nameservers updated`,
                description: t`They apply the next time the server restarts.`,
                type: 'success',
            })
        },
        onError: e =>
            toast.add({
                title: errorMessage(e, t`Couldn’t update the nameservers`),
                type: 'error',
            }),
    })

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>DNS nameservers</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent className={'space-y-2'}>
                {isError && !nameservers ? (
                    <CollectionErrorState onRetry={refetch} />
                ) : isLoading ? (
                    <Skeleton className={'h-24 w-full'} />
                ) : (
                    <>
                        {values.map((value, index) => {
                            const number = index + 1

                            return (
                                <div
                                    key={index}
                                    className={'flex items-center gap-2'}
                                >
                                    <Input
                                        value={value}
                                        placeholder={'1.1.1.1'}
                                        className={'font-mono'}
                                        onChange={e =>
                                            setValues(prev =>
                                                prev.map((v, i) =>
                                                    i === index
                                                        ? e.target.value
                                                        : v
                                                )
                                            )
                                        }
                                    />
                                    <Button
                                        variant={'ghost'}
                                        size={'icon'}
                                        aria-label={t`Remove nameserver ${number}`}
                                        className={'shrink-0'}
                                        onClick={() =>
                                            setValues(prev =>
                                                prev.filter(
                                                    (_, i) => i !== index
                                                )
                                            )
                                        }
                                    >
                                        <IconTrash className={'h-4 w-4'} />
                                    </Button>
                                </div>
                            )
                        })}
                        {values.length === 0 && (
                            <p className={'text-muted-foreground text-sm'}>
                                <Trans>
                                    None are set, so the server uses its node’s.
                                </Trans>
                            </p>
                        )}
                        {values.length < MAX_NAMESERVERS && (
                            <Button
                                variant={'outline'}
                                onClick={() => setValues(prev => [...prev, ''])}
                            >
                                <IconPlus className={'size-4'} />
                                <Trans>Add nameserver</Trans>
                            </Button>
                        )}
                    </>
                )}
            </CardContent>
            {dirty && (
                <CardFooter>
                    {/* When the change lands, beside the save that makes it. */}
                    <span>
                        {values.length === 0 ? (
                            <Trans>
                                With none, the server gets the ones a new server
                                would
                            </Trans>
                        ) : (
                            <Trans>
                                Applied on the next boot via cloud-init
                            </Trans>
                        )}
                    </span>
                    <div className={'flex items-center gap-2'}>
                        <Button
                            variant={'outline'}
                            onClick={() =>
                                nameservers && setValues(nameservers)
                            }
                            disabled={isPending}
                        >
                            <Trans>Reset</Trans>
                        </Button>
                        <Button
                            onClick={() => save()}
                            loading={isPending}
                            disabled={!canSave}
                        >
                            <Trans>Save changes</Trans>
                        </Button>
                    </div>
                </CardFooter>
            )}
        </Card>
    )
}

export default NameserversCard
