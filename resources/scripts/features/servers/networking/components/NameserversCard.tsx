import { refreshServer } from '@/features/servers/detail/api.ts'
import {
    nameserverQueries,
    updateNameservers,
    useNameservers,
} from '@/features/servers/networking/api.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { isIpAddress } from '@/utils/validation.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconPlus, IconTrash } from '@tabler/icons-react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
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
import { FieldError } from '@/components/ui/Field'
import { Input } from '@/components/ui/Input'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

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
    // Marked once saving was tried, not while an address is being typed.
    const [isChecked, setIsChecked] = useState(false)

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
            void refreshServer(uuid)
            toast.add({
                title: t`Nameservers updated`,
                description: t`They apply the next time the server restarts.`,
                type: 'success',
            })
        },
        onError: e =>
            toast.add({
                title: t`Couldn’t update the nameservers`,
                description: getApiErrorReason(e),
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
                            const address = value.trim()
                            const isWrong = isChecked && !isIpAddress(address)

                            return (
                                <div key={index} className={'space-y-1'}>
                                    <div className={'flex items-center gap-2'}>
                                        <Input
                                            aria-label={t`Nameserver ${number}`}
                                            aria-invalid={isWrong}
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
                                    {isWrong && (
                                        <FieldError>
                                            {t`${address} isn't an IP address.`}
                                        </FieldError>
                                    )}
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
                            onClick={() => {
                                const isRight = values.every(value =>
                                    isIpAddress(value.trim())
                                )
                                setIsChecked(!isRight)
                                if (isRight) save()
                            }}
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
