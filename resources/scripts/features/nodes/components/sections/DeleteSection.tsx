import { Trans } from '@lingui/react/macro'

import { Button } from '@/components/ui/Button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { settingRow } from '@/components/ui/Field/field-styles.ts'

/** The last card in a node's settings. The button acts at once, apart from the form around it. */
const DeleteSection = ({ onDelete }: { onDelete: () => void }) => (
    <Card>
        <CardHeader>
            <CardTitle>
                <Trans>Delete node</Trans>
            </CardTitle>
        </CardHeader>
        <CardContent variant={'flush'}>
            <div className={settingRow}>
                <p className={'text-muted-foreground'}>
                    <Trans>
                        Removes the node, its storages, networks and ISOs from
                        Convoy. The Proxmox host isn’t changed.
                    </Trans>
                </p>
                <Button
                    type={'button'}
                    variant={'destructiveOutline'}
                    onClick={onDelete}
                >
                    <Trans>Delete</Trans>
                </Button>
            </div>
        </CardContent>
    </Card>
)

export default DeleteSection
