import { cn } from '@/utils'
import { ComponentProps } from 'react'

/*
 * Isometric line art for empty states, ported from the Empty board's
 * generator (`iso()` in its renderVals). A scene is built from rounded slabs:
 * each slab gets a shaded side (the visible half of its outline, shaded from
 * light to dark as the face turns away), a white top, and a grey outline.
 * A ghost slab is a dashed outline only: the thing that is missing.
 *
 * Colours are CSS variables on the <svg>, so the art follows the theme. Only
 * for empty states: Eric rejected it next to live data.
 */

type Point3 = [number, number, number]

interface Shape {
    d: string
    fill: string
    stroke: string
    strokeWidth: number
    dash?: string
}

export interface IsoScene {
    width: number
    height: number
    viewBox: string
    shapes: Shape[]
}

export type IsoSlab = (
    x: number,
    y: number,
    z: number,
    w: number,
    d: number,
    h: number,
    r: number,
    ghost?: boolean
) => void

export type IsoLine = (
    a: Point3,
    b: Point3,
    stroke?: string,
    strokeWidth?: number
) => void

const INK = 'var(--iso-ink)'
const GHOST = 'var(--iso-ghost)'
const TOP = 'var(--iso-top)'

/** The side's shade, `t` from 0 (facing the light) to 1 (turned away). */
const shade = (t: number) =>
    `color-mix(in srgb, var(--iso-side-dark) ${(t * 100).toFixed(1)}%, var(--iso-side-light))`

/**
 * Builds a scene at scale `k`. `build` calls `slab` and `line` with
 * coordinates in the scene's own units (x right-down, y left-down, z up).
 */
export const buildIsoScene = (
    k: number,
    build: (slab: IsoSlab, line: IsoLine) => void
): IsoScene => {
    const raw: Array<Omit<Shape, 'd'> & { pts: number[][]; close: boolean }> =
        []
    const P = (x: number, y: number, z: number) => [
        (x - y) * 0.866 * k,
        ((x + y) * 0.5 - z) * k,
    ]
    const add = (
        pts: number[][],
        o: {
            close?: boolean
            fill?: string
            stroke?: string
            sw?: number
            dash?: string
        }
    ) =>
        raw.push({
            pts,
            close: !!o.close,
            fill: o.fill ?? 'none',
            stroke: o.stroke ?? 'none',
            strokeWidth: o.sw ?? 1.5,
            dash: o.dash,
        })

    const outline = (x: number, y: number, w: number, d: number, r: number) => {
        const N = 12
        const out: number[][] = []
        const corners: Array<[number, number, number]> = [
            [x + w - r, y + r, 270],
            [x + w - r, y + d - r, 0],
            [x + r, y + d - r, 90],
            [x + r, y + r, 180],
        ]
        corners.forEach(([cx, cy, a0]) => {
            for (let i = 0; i <= N; i++) {
                const a = ((a0 + (90 * i) / N) * Math.PI) / 180
                out.push([cx + r * Math.cos(a), cy + r * Math.sin(a)])
            }
        })
        return out
    }

    const slab: IsoSlab = (x, y, z, w, d, h, r, ghost) => {
        const pts = outline(x, y, w, d, r)
        const run: number[][] = []
        for (let i = 0; i < pts.length - 1; i++) {
            const a = pts[i]
            const b = pts[i + 1]
            const nx = b[1] - a[1]
            const ny = a[0] - b[0]
            // Only the faces turned towards the viewer are drawn.
            if (nx + ny <= 1e-6) continue
            let t = Math.min(1, Math.max(0, Math.atan2(ny, nx) / (Math.PI / 2)))
            t = t * t * (3 - 2 * t)
            if (!ghost) {
                add(
                    [
                        P(a[0], a[1], z + h),
                        P(b[0], b[1], z + h),
                        P(b[0], b[1], z),
                        P(a[0], a[1], z),
                    ],
                    { close: true, fill: shade(t), stroke: shade(t), sw: 0.6 }
                )
            }
            if (!run.length) run.push(a)
            run.push(b)
        }
        const side = [
            P(run[0][0], run[0][1], z + h),
            ...run.map(p => P(p[0], p[1], z)),
            P(run[run.length - 1][0], run[run.length - 1][1], z + h),
        ]
        const top = pts.map(p => P(p[0], p[1], z + h))
        if (ghost) {
            add(side, { stroke: GHOST, dash: '3 3.5' })
            add(top, { close: true, stroke: GHOST, dash: '3 3.5' })
            return
        }
        add(side, { stroke: INK })
        add(top, { close: true, fill: TOP, stroke: INK })
    }

    const line: IsoLine = (a, b, stroke, sw) =>
        add([P(a[0], a[1], a[2]), P(b[0], b[1], b[2])], {
            stroke: stroke ?? INK,
            sw,
        })

    build(slab, line)

    const xs = raw.flatMap(s => s.pts.map(p => p[0]))
    const ys = raw.flatMap(s => s.pts.map(p => p[1]))
    const minX = Math.min(...xs) - 1.5
    const minY = Math.min(...ys) - 1.5
    const width = Math.max(...xs) - minX + 1.5
    const height = Math.max(...ys) - minY + 1.5

    return {
        width,
        height,
        viewBox: `0 0 ${width.toFixed(1)} ${height.toFixed(1)}`,
        shapes: raw.map(({ pts, close, ...shape }) => ({
            ...shape,
            d:
                'M' +
                pts
                    .map(
                        p =>
                            `${(p[0] - minX).toFixed(2)} ${(p[1] - minY).toFixed(2)}`
                    )
                    .join('L') +
                (close ? 'Z' : ''),
        })),
    }
}

/*
 * The theme. Light values are the board's; dark keeps the same structure: a
 * top that reads as the card, sides that recede, an outline that is the
 * faint text colour.
 */
const palette = [
    '[--iso-ink:#868e96] [--iso-ghost:#a9afb6] [--iso-top:#ffffff]',
    '[--iso-side-light:#f4f5f7] [--iso-side-dark:#cdd1d6]',
    'dark:[--iso-ink:#80838d] dark:[--iso-ghost:#5a6169] dark:[--iso-top:#26282b]',
    'dark:[--iso-side-light:#1e1f22] dark:[--iso-side-dark:#111113]',
].join(' ')

interface IsoArtProps extends Omit<ComponentProps<'svg'>, 'viewBox'> {
    scene: IsoScene
    /** Multiplies the scene's natural size. */
    scale?: number
}

/** Draws a scene from `buildIsoScene` at its natural size (times `scale`). */
const IsoArt = ({ scene, scale = 1, className, ...props }: IsoArtProps) => (
    <svg
        aria-hidden
        viewBox={scene.viewBox}
        width={Math.round(scene.width * scale)}
        height={Math.round(scene.height * scale)}
        className={cn('max-w-full shrink-0', palette, className)}
        {...props}
    >
        {scene.shapes.map((shape, index) => (
            <path
                key={index}
                d={shape.d}
                style={{ fill: shape.fill, stroke: shape.stroke }}
                strokeWidth={shape.strokeWidth}
                strokeDasharray={shape.dash}
                strokeLinejoin={'round'}
                strokeLinecap={'round'}
            />
        ))}
    </svg>
)

/*
 * The scenes empty states use. Built once at module load; they are static.
 */

/** Two slabs and a dashed one on top: the thing that is not there yet. */
const stackScene = buildIsoScene(1.15, slab => {
    slab(0, 0, 0, 64, 64, 8, 15)
    slab(0, 0, 13, 64, 64, 8, 15)
    slab(0, 0, 32, 64, 64, 8, 15, true)
})

/** A plate with two dashed slabs over it: nothing matched. */
const searchScene = buildIsoScene(1.15, slab => {
    slab(-6, -6, -6, 76, 76, 4, 18)
    slab(0, 0, 7, 64, 64, 8, 15, true)
    slab(0, 0, 26, 64, 64, 8, 15, true)
})

/** Two slabs, the top one's light red: something failed. */
const alertScene = buildIsoScene(1.15, (slab, line) => {
    for (const i of [0, 1]) {
        const z = i * 19
        slab(0, 0, z, 64, 64, 13, 14)
        line([12, 64, z + 6.5], [30, 64, z + 6.5])
        line(
            [46, 64, z + 6.5],
            [46.01, 64, z + 6.5],
            i === 1 ? 'var(--danger)' : 'var(--success)',
            3.2
        )
    }
})

export const isoScenes = {
    stack: stackScene,
    search: searchScene,
    alert: alertScene,
}

export type IsoSceneName = keyof typeof isoScenes

interface EmptyArtProps extends Omit<IsoArtProps, 'scene'> {
    name?: IsoSceneName
}

/** One of the stock empty-state scenes. */
export const EmptyArt = ({ name = 'stack', ...props }: EmptyArtProps) => (
    <IsoArt scene={isoScenes[name]} {...props} />
)

export default IsoArt
