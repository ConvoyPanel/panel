import { cn } from '@/utils'

const WIDTH = 80
const HEIGHT = 28
/** Room for half the stroke and its round caps at the top and bottom. */
const INSET = 2

/**
 * A metric tile's trend: one 1.5px line, no fill, no axis (Dashboard board).
 *
 * `color` is a CSS colour: faint grey by default, as on the board, where the
 * tiles are counts rather than one resource; a resource's series token
 * (`var(--chart-memory)`) when the line is that resource. Not
 * `var(--primary)`: primary is ink, and an ink line reads as text.
 *
 * A flat series sits on the middle line rather than the floor, so "no
 * change" does not read as "nothing".
 */
const Sparkline = ({
    series,
    color = 'var(--faint)',
    className,
}: {
    series: number[]
    color?: string
    className?: string
}) => {
    if (series.length < 2) {
        return null
    }

    const min = Math.min(...series)
    const max = Math.max(...series)
    const span = max - min
    const step = WIDTH / (series.length - 1)

    const points = series
        .map((value, index) => {
            const y =
                span === 0
                    ? HEIGHT / 2
                    : HEIGHT -
                      INSET -
                      ((value - min) / span) * (HEIGHT - INSET * 2)

            return `${(index * step).toFixed(1)},${y.toFixed(1)}`
        })
        .join(' ')

    return (
        <svg
            aria-hidden
            width={WIDTH}
            height={HEIGHT}
            viewBox={`0 0 ${WIDTH} ${HEIGHT}`}
            fill={'none'}
            className={cn('shrink-0 overflow-visible', className)}
        >
            <polyline
                points={points}
                stroke={color}
                strokeWidth={1.5}
                strokeLinejoin={'round'}
                strokeLinecap={'round'}
            />
        </svg>
    )
}

export default Sparkline
