import { cn } from '@/utils'
import { HTMLAttributes } from 'react'

import { settingRow } from '@/components/ui/Field/field-styles.ts'

import SwitchForm, { type SwitchFormProps } from './SwitchForm'

interface Props extends Omit<SwitchFormProps, 'formItemProps'> {
    label: string
    /** Row chrome; pass `px-0` when the row sits in already padded content. */
    className?: string
}

/**
 * A setting that is on or off, as a row in a settings card: label and an
 * optional hint on the left at the card's 16px inset, the switch on the right,
 * a hairline between consecutive rows (Settings board). Put the rows straight
 * into a `flush` card so the hairlines reach its edges (not `rows`, which draws
 * its own borders):
 *
 *     <CardContent variant={'flush'}>
 *         <SwitchRow name={'allowNameChange'} label={'Display name'}
 *             description={'Shown on their account.'} />
 *         <SwitchRow name={'allowEmailChange'} label={'Email address'} />
 *     </CardContent>
 *
 * Inside a form or a wizard, a yes-or-no question is a `CheckboxForm` instead.
 */
const SwitchRow = ({ className, ...props }: Props) => (
    <SwitchForm
        {...props}
        formItemProps={
            {
                'data-slot': 'setting-row',
                'className': cn(settingRow, className),
            } as HTMLAttributes<HTMLDivElement>
        }
    />
)

export default SwitchRow
