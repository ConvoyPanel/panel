import { Tag } from '@/components/ui/Badge'

interface Props {
    tags: string[]
    /** How many to show before "+2". @default 2 */
    max?: number
}

/** The first tags of a list on one line, and how many more there are. */
const TagList = ({ tags, max = 2 }: Props) => {
    const shown = tags.slice(0, max)
    const more = tags.slice(max)

    if (tags.length === 0) return null

    return (
        <span className='flex min-w-0 items-center gap-1'>
            {shown.map(tag => (
                <Tag key={tag} className='text-muted-foreground'>
                    {tag}
                </Tag>
            ))}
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
