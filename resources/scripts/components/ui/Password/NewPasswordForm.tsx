import useClipboard from '@/hooks/use-clipboard.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconCheck, IconCopy, IconEye, IconEyeOff } from '@tabler/icons-react'
import { type ReactNode, useRef, useState } from 'react'
import { useFormContext } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import {
    FormControl,
    FormDescription,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/Form'
import {
    InputGroup,
    InputGroupAddon,
    InputGroupButton,
    InputGroupInput,
} from '@/components/ui/InputGroup'

import PasswordOptions from './PasswordOptions.tsx'
import {
    type PasswordRecipe,
    type PasswordUse,
    makePassword,
    newDraws,
    withRequired,
} from './password-generator.ts'
import usePasswordRecipe from './use-password-recipe.ts'

interface Props {
    name: string
    label: string
    use: PasswordUse
    /** The field the password is repeated in, which Generate fills as well. */
    confirmationName?: string
    description?: ReactNode
}

/** A password being set: typed, or generated, shown and copied. */
const NewPasswordForm = ({
    name,
    label,
    use,
    confirmationName,
    description,
}: Props) => {
    const { t } = useLingui()
    const { setValue, getValues } = useFormContext()
    const { copy, copied } = useClipboard({ timeout: 1400 })
    const item = useRef<HTMLDivElement>(null)
    const [isShown, setIsShown] = useState(false)
    const [isOpen, setIsOpen] = useState(false)
    const [stored, remember] = usePasswordRecipe()
    const recipe = withRequired(stored, use)
    const draws = useRef(newDraws())
    const latest = useRef(0)

    const fill = async (next: PasswordRecipe) => {
        const request = ++latest.current
        const password = await makePassword(next, draws.current)

        // The word list was still loading when the settings changed again.
        if (request !== latest.current) return

        for (const field of [name, confirmationName]) {
            if (field) {
                setValue(field, password, {
                    shouldDirty: true,
                    shouldValidate: true,
                })
            }
        }
        setIsShown(true)
    }

    const fillNew = () => {
        draws.current = newDraws()
        void fill(recipe)
    }

    return (
        <FormField
            name={name}
            render={({ field, formState }) => (
                <FormItem ref={item}>
                    <div className={'flex items-center justify-between gap-2'}>
                        <FormLabel>{label}</FormLabel>
                        <span className={'flex items-center gap-1'}>
                            <Button
                                type={'button'}
                                variant={'link'}
                                className={'text-hint'}
                                disabled={formState.isSubmitting}
                                onClick={fillNew}
                            >
                                <Trans>Generate</Trans>
                            </Button>
                            <PasswordOptions
                                open={isOpen}
                                onOpenChange={open => {
                                    setIsOpen(open)
                                    // The settings show in the field, so there
                                    // has to be a password in it.
                                    if (open && !getValues(name)) fillNew()
                                }}
                                anchor={item}
                                recipe={recipe}
                                use={use}
                                onChange={next => {
                                    remember(next)
                                    void fill(withRequired(next, use))
                                }}
                                onRepeat={fillNew}
                            />
                        </span>
                    </div>
                    <InputGroup>
                        <FormControl>
                            <InputGroupInput
                                {...field}
                                type={isShown ? 'text' : 'password'}
                                autoComplete={'new-password'}
                                // While it's shown it's plain text to the browser.
                                autoCapitalize={'none'}
                                autoCorrect={'off'}
                                spellCheck={false}
                                readOnly={formState.isSubmitting}
                            />
                        </FormControl>
                        <InputGroupAddon
                            align={'inline-end'}
                            className={'gap-0.5'}
                        >
                            <InputGroupButton
                                size={'icon-xs'}
                                aria-label={
                                    isShown
                                        ? t`Hide password`
                                        : t`Show password`
                                }
                                onClick={() => setIsShown(shown => !shown)}
                            >
                                {isShown ? <IconEyeOff /> : <IconEye />}
                            </InputGroupButton>
                            <InputGroupButton
                                size={'icon-xs'}
                                aria-label={t`Copy password`}
                                disabled={!field.value}
                                onClick={() => copy(field.value)}
                            >
                                {copied ? <IconCheck /> : <IconCopy />}
                            </InputGroupButton>
                        </InputGroupAddon>
                    </InputGroup>
                    {description && (
                        <FormDescription>{description}</FormDescription>
                    )}
                    <FormMessage />
                </FormItem>
            )}
        />
    )
}

export default NewPasswordForm
