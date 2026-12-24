import { Link } from '@tanstack/react-router'

import { Tag } from '@/components/ui/Badge'

interface Props {
    tags: string[]
    /** How many to show before "+2". @default 2 */
    max?: number
    /** The list a tag opens, filtered to what carries it. */
    to?: '/admin/servers' | '/admin/nodes'
}

/** The first tags of a list on one line, and how many more there are. */
const TagList = ({ tags, max = 2, to }: Props) => {
    const shown = tags.slice(0, max)
    const more = tags.slice(max)

    if (tags.length === 0) return null

    return (
        <span className='flex min-w-0 items-center gap-1'>
            {shown.map(tag =>
                to ? (
                    <Link
                        key={tag}
                        to={to}
                        search={{ tags: tag }}
                        className='rounded-control'
                    >
                        <Tag className='text-muted-foreground hover:text-foreground'>
                            {tag}
                        </Tag>
                    </Link>
                ) : (
                    <Tag key={tag} className='text-muted-foreground'>
                        {tag}
                    </Tag>
                )
            )}
            {more.length > 0 && (
                <span
                    className='text-hint text-muted-foreground pl-1 whitespace-nowrap'
                    title={more.join(', ')}
                >
                    +{more.length}
                </span>
            )}
        </span>
    )
}

export default TagList
