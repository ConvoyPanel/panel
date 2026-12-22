import { useNodeTags } from '@/features/nodes/api.ts'
import { Trans, useLingui } from '@lingui/react/macro'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { InputForm, TagsForm } from '@/components/ui/Forms'

/**
 * How the node is labelled and grouped in Convoy. Shared by the create page and
 * the node's settings tab, which differ here only in the values they load.
 *
 * The Card carries `@container` so the field grid keys off the card's own width
 * rather than the page's: the two routes wrap it at different widths, and a
 * shared section should not have to know which one it is in.
 */
const GeneralSection = () => {
    const { t } = useLingui()
    const { data: tags } = useNodeTags()

    return (
        <Card className={'@container'}>
            <CardHeader>
                <CardTitle>
                    <Trans>General</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent className={'grid grid-cols-1 gap-3 @2xl:grid-cols-3'}>
                <InputForm name={'displayName'} label={t`Display name`} />
                <div className={'@2xl:col-span-2'}>
                    <TagsForm
                        name={'tags'}
                        label={t`Tags`}
                        placeholder={'fra, nvme'}
                        suggestions={tags}
                    />
                </div>
            </CardContent>
        </Card>
    )
}

export default GeneralSection
