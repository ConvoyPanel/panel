import PenaltyActionFields from '@/features/bandwidth/components/PenaltyActionFields.tsx'
import {
    OveragePenalty,
    describePenalty,
} from '@/features/bandwidth/overage-penalty.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useFormContext, useWatch } from 'react-hook-form'

import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/Form'
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@/components/ui/ToggleGroup'

interface Props {
    /** The tier this field falls back to when left on Inherit. */
    inheritedFrom: OveragePenalty | null
    /** That tier, named in the inherit copy. */
    inheritedLabel: 'global' | 'node'
}

/**
 * Segmented Inherit | Custom control for a quota-overage penalty override.
 * On Inherit the field sends null and shows the resolved effective value; on
 * Custom it reveals the action, plus a rate when the action is a throttle.
 *
 * The global tier can't inherit, so it renders {@see PenaltyActionFields} on its
 * own instead of using this.
 */
const OveragePenaltyFields = ({ inheritedFrom, inheritedLabel }: Props) => {
    const { t } = useLingui()
    const { control } = useFormContext()
    const penalty = describePenalty(inheritedFrom)
    const mode = useWatch({ control, name: 'overagePenaltyMode' })

    return (
        <div className={'space-y-3'}>
            <FormField
                name={'overagePenaltyMode'}
                render={({ field }) => (
                    <FormItem>
                        <FormLabel>
                            <Trans>Overage penalty</Trans>
                        </FormLabel>
                        <FormControl>
                            <SegmentedControl
                                size={'lg'}
                                value={field.value}
                                onValueChange={field.onChange}
                                aria-label={t`Overage penalty mode`}
                            >
                                <SegmentedControlItem value={'inherit'}>
                                    <Trans>Inherit</Trans>
                                </SegmentedControlItem>
                                <SegmentedControlItem value={'custom'}>
                                    <Trans>Custom</Trans>
                                </SegmentedControlItem>
                            </SegmentedControl>
                        </FormControl>
                        <FormMessage />
                    </FormItem>
                )}
            />

            {mode === 'inherit' ? (
                <p className={'text-muted-foreground text-sm'}>
                    {inheritedLabel === 'node' ? (
                        <Trans>Effective: {penalty} (from node)</Trans>
                    ) : (
                        <Trans>Effective: {penalty} (from global)</Trans>
                    )}
                </p>
            ) : (
                <PenaltyActionFields />
            )}
        </div>
    )
}

export default OveragePenaltyFields
