import { cn } from '@/utils'
import { useLingui } from '@lingui/react/macro'
import { IconSearch } from '@tabler/icons-react'
import { ComponentProps } from 'react'

import {
    InputGroup,
    InputGroupAddon,
    InputGroupInput,
} from '@/components/ui/InputGroup'

interface SearchInputProps extends Omit<ComponentProps<'input'>, 'type'> {
    /** Width and placement; the height is fixed at the toolbar's 34px. */
    className?: string
}

/**
 * The list-page search: 34px, so it lines up with the toolbar's buttons and
 * segmented filter rather than with the 36px form fields, with the search icon
 * inside its leading edge (Servers board). Give it a width at the call site,
 * e.g. `w-full sm:w-[260px]`.
 */
const SearchInput = ({
    className,
    placeholder,
    ...props
}: SearchInputProps) => {
    const { t } = useLingui()
    const label = placeholder ?? t`Search`

    return (
        <InputGroup className={cn('h-[34px]', className)}>
            <InputGroupAddon>
                <IconSearch aria-hidden />
            </InputGroupAddon>
            <InputGroupInput
                type={'search'}
                placeholder={label}
                aria-label={props['aria-label'] ?? label}
                className={'[&::-webkit-search-cancel-button]:hidden'}
                {...props}
            />
        </InputGroup>
    )
}

export default SearchInput
