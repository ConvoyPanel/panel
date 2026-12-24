import { plural, t } from '@lingui/core/macro'
import { Link } from '@tanstack/react-router'

import { Tag } from '@/components/ui/Badge'
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/Popover'

interface Props {
    tags: string[]
    /** How many to show before "+2". @default 2 */
    max?: number
    /** The list a tag opens, filtered to what carries it. */
    to?: '/admin/servers' | '/admin/nodes'
}

const LinkedTag = ({ tag, to }: { tag: string } & Pick<Props, 'to'>) =>
    to ? (
        <Link
            to={to}
            search={{ tags: tag }}
            className='rounded-control max-w-full'
        >
            <Tag className='text-muted-foreground hover:text-foreground max-w-full'>
                {tag}
            </Tag>
        </Link>
    ) : (
        <Tag className='text-muted-foreground max-w-full'>{tag}</Tag>
    )

/** The first tags of a list on one line, and how many more there are. */
const TagList = ({ tags, max = 2, to }: Props) => {
    const shown = tags.slice(0, max)
    const more = tags.slice(max)

    if (tags.length === 0) return null

    return (
        <span className='flex min-w-0 items-center gap-1'>
            {shown.map(tag => (
                <LinkedTag key={tag} tag={tag} to={to} />
            ))}
            {more.length > 0 && (
                <Popover>
                    <PopoverTrigger
                        aria-label={plural(more.length, {
                            one: '# more tag',
                            other: '# more tags',
                        })}
                        className='text-hint text-muted-foreground hover:text-foreground focus-visible:shadow-focus rounded-tile px-1 leading-5 whitespace-nowrap outline-none'
                    >
                        +{more.length}
                    </PopoverTrigger>
                    <PopoverContent
                        aria-label={t`Tags`}
                        className='flex w-auto max-w-72 flex-row flex-wrap gap-1 p-3'
                    >
                        {tags.map(tag => (
                            <LinkedTag key={tag} tag={tag} to={to} />
                        ))}
                    </PopoverContent>
                </Popover>
            )}
        </span>
    )
}

export default TagList
