import { cn } from '@/utils'
import { useEffect, useState } from 'react'

interface Props {
    name?: string | null
    src?: string | null
    className?: string
}

/** "Ada Lovelace" → "A". One letter, as on the boards: two crowd a 20px table avatar. */
const initialOf = (name?: string | null): string =>
    (name ?? '').trim().charAt(0).toUpperCase()

/*
 * Four tints, picked from the name so the same person keeps the same colour on
 * every screen. Spelled out in full so Tailwind's scanner sees each class.
 */
const tints = [
    'bg-avatar-purple text-avatar-purple-foreground',
    'bg-avatar-green text-avatar-green-foreground',
    'bg-avatar-teal text-avatar-teal-foreground',
    'bg-avatar-pink text-avatar-pink-foreground',
] as const

const tintOf = (name?: string | null): string => {
    let hash = 0

    for (const char of name ?? '') {
        hash = (hash * 31 + char.charCodeAt(0)) | 0
    }

    return tints[Math.abs(hash) % tints.length]!
}

/**
 * An account's picture, or its initial on a tint when it has none.
 *
 * Sized entirely by the caller through `className`, so the same component fills
 * the header button, a sidebar header and a table row without a size prop that
 * has to grow an entry every time one of those changes. The letter inherits the
 * font size, so a 20px avatar in a table passes `text-[11px]` with its `size-5`.
 */
const UserAvatar = ({ name, src, className }: Props) => {
    const [failed, setFailed] = useState(false)

    // A new picture is a new URL, so this resets when one is uploaded — without
    // it a single broken load would keep showing initials for the session.
    useEffect(() => setFailed(false), [src])

    const showImage = src && !failed

    return (
        <span
            className={cn(
                'grid size-8 shrink-0 place-items-center overflow-hidden rounded-full text-xs leading-none font-medium select-none',
                showImage ? 'bg-muted' : tintOf(name),
                className
            )}
            aria-hidden
        >
            {showImage ? (
                <img
                    src={src}
                    alt=''
                    className={'size-full object-cover'}
                    onError={() => setFailed(true)}
                />
            ) : (
                initialOf(name)
            )}
        </span>
    )
}

export default UserAvatar
