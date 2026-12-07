import { cn } from '@/utils'
import { ComponentProps } from 'react'

/*
 * Isometric line art for empty states and the node connectivity diagram,
 * ported from the Empty board's generator (`iso()` in its renderVals). A scene is built from solids: each
 * gets shaded sides (shaded from light to dark as a side turns away), a
 * white top, and a grey outline. A ghost is a dashed outline only: the thing
 * that is not there yet.
 *
 * `slab` is the board's rounded box. `extrude` pushes any flat outline up
 * into a solid, concave or with holes: a key, a shield, a glyph raised on a
 * tile. `line` and `path` draw marks on a face: a groove, a vent, a seam.
 *
 * Colours are CSS variables on the <svg>, so the art follows the theme. The
 * scenes here lie flat and belong to empty states; the upright ones in
 * StandingArt.ts are the actors of the connectivity diagram. Not decoration
 * for cards of live data: that was tried and rejected.
 */

/** A point on the ground (x, y). */
export type Point2 = [number, number]

export type Point3 = [number, number, number]

interface Shape {
    d: string
    fill: string
    stroke: string
    strokeWidth: number
    dash?: string
    /** `d` has holes: later subpaths cut out of the first. */
    evenOdd?: boolean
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

export interface IsoExtrudeOptions {
    /** Outlines cut out of the shape, through its whole height. */
    holes?: Point2[][]
    /**
     * Picks the edges where one solid was split into parts, to draw the parts
     * at different points in the order (two links that pass over and under
     * each other). Those edges get no side and no outline.
     */
    cut?: (a: Point2, b: Point2) => boolean
    /** The top's fill. White by default. */
    top?: string
    /**
     * Only the outline you would see, dashed in the ghost colour. It hides
     * nothing, so draw it before the solids in front of it; with no height it
     * is an outline on the ground.
     */
    ghost?: boolean
    /**
     * Whether a ghost's feet (the bottom edge of its visible sides) are
     * drawn. Leave them off where they would repeat an edge already drawn,
     * as for a ghost resting on a solid of the same outline.
     */
    feet?: boolean
}

/**
 * Pushes a flat outline up into a solid, from `z` to `z + h`. The outline is
 * any simple polygon; curves are given as points.
 */
export type IsoExtrude = (
    outline: Point2[],
    z: number,
    h: number,
    options?: IsoExtrudeOptions
) => void

export type IsoLine = (
    a: Point3,
    b: Point3,
    stroke?: string,
    strokeWidth?: number
) => void

export interface IsoPathOptions {
    close?: boolean
    /** The ink by default. */
    stroke?: string
    strokeWidth?: number
    /** Dashed, in the ghost colour. */
    ghost?: boolean
}

/** A polyline through scene points (a polygon when closed): a mark on a face. */
export type IsoPath = (points: Point3[], options?: IsoPathOptions) => void

/** What a scene draws with. */
export interface IsoDraw {
    slab: IsoSlab
    extrude: IsoExtrude
    line: IsoLine
    path: IsoPath
}

const INK = 'var(--iso-ink)'
const GHOST = 'var(--iso-ghost)'
const TOP = 'var(--iso-top)'
const DASH = '3 3.5'

/** The side's shade, `t` from 0 (facing the light) to 1 (turned away). */
const shade = (t: number) =>
    `color-mix(in srgb, var(--iso-side-dark) ${(t * 100).toFixed(1)}%, var(--iso-side-light))`

/** The shade of a face whose normal points along (nx, ny) on the ground. */
const tone = (nx: number, ny: number) => {
    const t = Math.min(1, Math.max(0, Math.atan2(ny, nx) / (Math.PI / 2)))
    return t * t * (3 - 2 * t)
}

/**
 * Twice an outline's signed area: positive when each edge's normal (dy, -dx)
 * points out of it, as for `outline` and `circle`.
 */
const area2 = (pts: Point2[]) =>
    pts.reduce((sum, a, i) => {
        const b = pts[(i + 1) % pts.length]
        return sum + a[0] * b[1] - b[0] * a[1]
    }, 0)

/** Where a point lands across the screen (screen x is u times a constant). */
const across = (p: Point2) => p[0] - p[1]

/** A rounded rectangle on the ground, as points. */
export const outline = (
    x: number,
    y: number,
    w: number,
    d: number,
    r: number
) => {
    const N = 12
    const out: Point2[] = []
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

interface Wall {
    a: Point2
    b: Point2
    /** The outward normal, not normalised. */
    nx: number
    ny: number
    cut: boolean
    visible: boolean
    loop: number
    /** Position in its loop. */
    at: number
    /** Which unbroken run of visible sides it is in. */
    run: number
}

/** Where a scene point lands on the screen at scale `k`. */
export type IsoProjection = (
    x: number,
    y: number,
    z: number,
    k: number
) => number[]

/**
 * Builds a scene at scale `k`. `build` draws in scene units (x right-down,
 * y left-down, z up), back to front: a later shape covers an earlier one.
 *
 * `project` replaces the isometric projection. Which sides face the viewer is
 * still worked out on the ground's own axes, so it has to keep the viewer on
 * the ground's x = y diagonal, as `standing` in StandingArt.ts does.
 */
export const buildIsoScene = (
    k: number,
    build: (draw: IsoDraw) => void,
    project?: IsoProjection
): IsoScene => {
    const raw: Array<
        Omit<Shape, 'd'> & { subpaths: number[][][]; close: boolean }
    > = []
    const P = (x: number, y: number, z: number) =>
        project
            ? project(x, y, z, k)
            : [(x - y) * 0.866 * k, ((x + y) * 0.5 - z) * k]
    const Q = (p: Point2, z: number) => P(p[0], p[1], z)
    const add = (
        subpaths: number[][][],
        o: {
            close?: boolean
            fill?: string
            stroke?: string
            sw?: number
            dash?: string
            evenOdd?: boolean
        }
    ) =>
        raw.push({
            subpaths,
            close: !!o.close,
            fill: o.fill ?? 'none',
            stroke: o.stroke ?? 'none',
            strokeWidth: o.sw ?? 1.5,
            dash: o.dash,
            evenOdd: o.evenOdd,
        })

    const extrude: IsoExtrude = (shape, z, h, o = {}) => {
        const top = z + h
        // Each loop is turned so every edge's normal (dy, -dx) points out of
        // the solid: the outline one way round, its holes the other.
        const loops = [shape, ...(o.holes ?? [])].map((pts, i) => {
            const list = area2(pts) > 0 === (i === 0) ? pts : [...pts].reverse()
            return list.filter((p, j) => {
                const q = list[(j || list.length) - 1]
                return Math.hypot(p[0] - q[0], p[1] - q[1]) > 1e-9
            })
        })
        let runs = 0
        const walls = loops.map((pts, loop) => {
            const edges = pts.map((a, i): Wall => {
                const b = pts[(i + 1) % pts.length]
                const nx = b[1] - a[1]
                const ny = a[0] - b[0]
                const cut = !!o.cut?.(a, b)
                // A side faces the viewer when it runs right to left.
                const visible = !cut && across(a) - across(b) > 1e-6
                return { a, b, nx, ny, cut, visible, loop, at: 0, run: 0 }
            })
            // Start where a run of visible sides starts, so a run that wraps
            // past the first point is still drawn in one piece.
            const start = Math.max(
                0,
                edges.findIndex(
                    (e, i) =>
                        e.visible && !edges[(i || edges.length) - 1].visible
                )
            )
            const out = [...edges.slice(start), ...edges.slice(0, start)]
            out.forEach((e, i) => {
                e.at = i
                if (e.visible && !out[(i || out.length) - 1].visible) runs++
                e.run = runs
            })
            return out
        })
        const prev = (w: Wall) =>
            walls[w.loop][(w.at || walls[w.loop].length) - 1]
        const next = (w: Wall) =>
            walls[w.loop][(w.at + 1) % walls[w.loop].length]
        // The vertical edge between two sides is part of the silhouette when
        // one side shows and the other is turned away, at an outside corner
        // (at an inside corner the solid itself hides it).
        const silhouette = (e: Wall, f: Wall) =>
            e.visible !== f.visible &&
            !e.cut &&
            !f.cut &&
            (e.b[0] - e.a[0]) * (f.b[1] - f.a[1]) -
                (e.b[1] - e.a[1]) * (f.b[0] - f.a[0]) >
                0
        // The outline of the top, leaving out cut edges.
        const rim = (style: { stroke: string; dash?: string }) => {
            for (const loop of walls) {
                const start = loop.findIndex(
                    (e, i) => !e.cut && loop[(i || loop.length) - 1].cut
                )
                if (start < 0) {
                    if (!loop[0].cut) {
                        add([loop.map(e => Q(e.a, top))], {
                            ...style,
                            close: true,
                        })
                    }
                    continue
                }
                let run: number[][] = []
                for (let i = 0; i < loop.length; i++) {
                    const e = loop[(start + i) % loop.length]
                    if (e.cut) {
                        if (run.length) add([run], style)
                        run = []
                        continue
                    }
                    if (!run.length) run.push(Q(e.a, top))
                    run.push(Q(e.b, top))
                }
                if (run.length) add([run], style)
            }
        }

        if (o.ghost) {
            const style = { stroke: GHOST, dash: DASH }
            // The feet of the outline's visible sides, with the silhouette's
            // vertical edges. A hole's far side is left out.
            for (const w of h > 0 ? walls[0] : []) {
                if (!w.visible || prev(w).visible) continue
                let e = w
                const feet = [Q(w.a, z)]
                for (; next(e).visible; e = next(e)) feet.push(Q(e.b, z))
                feet.push(Q(e.b, z))
                const ends = [
                    silhouette(prev(w), w) ? [Q(w.a, top), feet[0]] : [],
                    silhouette(e, next(e))
                        ? [feet[feet.length - 1], Q(e.b, top)]
                        : [],
                ]
                if (o.feet === false) {
                    for (const edge of ends) if (edge.length) add([edge], style)
                } else {
                    add(
                        [
                            [
                                ...ends[0].slice(0, 1),
                                ...feet,
                                ...ends[1].slice(1),
                            ],
                        ],
                        style
                    )
                }
            }
            rim(style)
            return
        }

        // Painter's order for the sides: where two overlap across the
        // screen, the one nearer the viewer (larger x + y at the same
        // x - y) goes later. Sides that nearly meet are ordered too, as a
        // side's inked foot reaches past its ends. Sides of one outline never
        // cross, so there is such an order; ties keep the outline's order.
        const sides = walls.flat().filter(w => w.visible)
        const depth = (w: Wall, u: number) => {
            const [ua, ub] = [across(w.a), across(w.b)]
            const t = (ua - Math.min(ua, Math.max(ub, u))) / (ua - ub)
            const [sa, sb] = [w.a[0] + w.a[1], w.b[0] + w.b[1]]
            return sa + t * (sb - sa)
        }
        const after = sides.map(() => [] as number[])
        const waiting = sides.map(() => 0)
        sides.forEach((w, i) =>
            sides.forEach((v, j) => {
                // The sides of one run follow each other right to left, so
                // they never overlap.
                if (j <= i || w.run === v.run) return
                const lo = Math.max(across(w.b), across(v.b))
                const hi = Math.min(across(w.a), across(v.a))
                if (hi - lo < -1.5) return
                const d = depth(w, (lo + hi) / 2) - depth(v, (lo + hi) / 2)
                if (Math.abs(d) < 1e-9) return
                const [first, then] = d < 0 ? [i, j] : [j, i]
                after[first].push(then)
                waiting[then]++
            })
        )
        // Of the sides free to go next, the one that carries on round the
        // outline goes first, so runs stay whole and their inked feet join.
        const order: Wall[] = []
        const ready = sides.map((_, i) => i).filter(i => !waiting[i])
        while (ready.length) {
            const prior = order[order.length - 1]
            const follow = prior
                ? ready.indexOf(sides.indexOf(next(prior)))
                : -1
            const pick =
                follow >= 0 ? follow : ready.indexOf(Math.min(...ready))
            const i = ready.splice(pick, 1)[0]
            order.push(sides[i])
            for (const j of after[i]) if (--waiting[j] === 0) ready.push(j)
        }
        // Should rounding ever leave a loop, the rest go in outline order.
        for (const w of sides) if (!order.includes(w)) order.push(w)

        // Each side is filled, then its foot is inked. Feet of sides that
        // follow each other round the outline and in the order are one line,
        // so the joins stay round; it is drawn before the next side that
        // could cover it.
        let ink: number[][] = []
        let last: Wall | undefined
        const flush = () => {
            if (!last) return
            if (silhouette(last, next(last))) ink.push(Q(last.b, top))
            add([ink], { stroke: INK })
            ink = []
            last = undefined
        }
        for (const w of order) {
            if (last && next(last) !== w) flush()
            const fill = shade(tone(w.nx, w.ny))
            add([[Q(w.a, top), Q(w.b, top), Q(w.b, z), Q(w.a, z)]], {
                close: true,
                fill,
                stroke: fill,
                sw: 0.6,
            })
            if (!last) {
                if (silhouette(prev(w), w)) ink.push(Q(w.a, top))
                ink.push(Q(w.a, z))
            }
            ink.push(Q(w.b, z))
            last = w
        }
        flush()

        // The top goes last: nothing of the same solid can cover it.
        const tops = loops.map(pts => pts.map(p => Q(p, top)))
        const fill = o.top ?? TOP
        if (!walls.some(loop => loop.some(e => e.cut))) {
            add(tops, { close: true, fill, stroke: INK, evenOdd: true })
            return
        }
        // Split: the fill's own edge closes the seam between the parts, and
        // the outline skips the cut edges.
        add(tops, { close: true, fill, stroke: fill, sw: 0.6, evenOdd: true })
        rim({ stroke: INK })
    }

    const slab: IsoSlab = (x, y, z, w, d, h, r, ghost) =>
        extrude(outline(x, y, w, d, r), z, h, { ghost })

    const line: IsoLine = (a, b, stroke, sw) =>
        add([[P(a[0], a[1], a[2]), P(b[0], b[1], b[2])]], {
            stroke: stroke ?? INK,
            sw,
        })

    const path: IsoPath = (points, o = {}) =>
        add([points.map(p => P(p[0], p[1], p[2]))], {
            close: o.close,
            stroke: o.ghost ? GHOST : (o.stroke ?? INK),
            sw: o.strokeWidth,
            dash: o.ghost ? DASH : undefined,
        })

    build({ slab, extrude, line, path })

    const all = raw.flatMap(s => s.subpaths.flat())
    const xs = all.map(p => p[0])
    const ys = all.map(p => p[1])
    const minX = Math.min(...xs) - 1.5
    const minY = Math.min(...ys) - 1.5
    const width = Math.max(...xs) - minX + 1.5
    const height = Math.max(...ys) - minY + 1.5

    return {
        width,
        height,
        viewBox: `0 0 ${width.toFixed(1)} ${height.toFixed(1)}`,
        shapes: raw.map(({ subpaths, close, ...shape }) => ({
            ...shape,
            d: subpaths
                .map(
                    pts =>
                        'M' +
                        pts
                            .map(
                                p =>
                                    `${(p[0] - minX).toFixed(2)} ${(p[1] - minY).toFixed(2)}`
                            )
                            .join('L') +
                        (close ? 'Z' : '')
                )
                .join(''),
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
                fillRule={shape.evenOdd ? 'evenodd' : undefined}
            />
        ))}
    </svg>
)

/*
 * The scenes empty states use. Each is one object, told apart by its shape or
 * by what is cut into or raised on its top. Where the empty state asks you to
 * add something, a ghost shows the thing to add, placed differently in each
 * scene: on top, beside, in a free slot, at the end of an arrow.
 *
 * Built once at module load; they are static. All are drawn at the board's
 * 1.15 and kept to about the footprint of `stack` (up to about 140 wide with
 * a ghost beside), so empty states stay the same size from page to page.
 */

export const K = 1.15

/** Points on an arc round (cx, cy), from `a0` to `a1` degrees, ends included. */
export const arc = (
    cx: number,
    cy: number,
    r: number,
    a0: number,
    a1: number,
    n = Math.max(2, Math.ceil(Math.abs(a1 - a0) / 7.5))
) =>
    Array.from({ length: n + 1 }, (_, i): Point2 => {
        const a = ((a0 + ((a1 - a0) * i) / n) * Math.PI) / 180
        return [cx + r * Math.cos(a), cy + r * Math.sin(a)]
    })

/** A circle on the ground, as points. */
export const circle = (cx: number, cy: number, r: number, n = 48) =>
    arc(cx, cy, r, 0, 360, n).slice(0, n)

/** Ground points lifted to height `z`. */
export const at = (pts: Point2[], z: number) =>
    pts.map(([x, y]): Point3 => [x, y, z])

/**
 * Lays a flat drawing on the ground centred on (cx, cy) along the ground's own
 * axes, as print on a tile's top reads: u runs up and to the right across the
 * screen, v up and to the left. For marks that belong to the surface, such as
 * text, rather than ones that face the viewer.
 */
const lying = (cx: number, cy: number, pts: Point2[]) =>
    pts.map(([u, v]): Point2 => [cx - v, cy - u])

/**
 * Lays a flat drawing on the ground centred on (cx, cy), its u running right
 * across the screen and v up it (away from the viewer): for glyphs and other
 * shapes that should face the viewer square on.
 */
const facing = (cx: number, cy: number, pts: Point2[]) =>
    pts.map(
        ([u, v]): Point2 => [
            cx + (u - v) * Math.SQRT1_2,
            cy - (u + v) * Math.SQRT1_2,
        ]
    )

/**
 * Rounds an outline's corners, with one radius for all or one per point.
 * Points where the outline bends by less than 20 degrees (along a curve) are
 * left alone, and a radius shrinks to fit short edges.
 */
export const rounded = (pts: Point2[], r: number | number[]) =>
    pts.flatMap((v, i): Point2[] => {
        const radius = typeof r === 'number' ? r : r[i]
        const a = pts[(i || pts.length) - 1]
        const b = pts[(i + 1) % pts.length]
        const l1 = Math.hypot(v[0] - a[0], v[1] - a[1])
        const l2 = Math.hypot(b[0] - v[0], b[1] - v[1])
        const d1 = [(v[0] - a[0]) / l1, (v[1] - a[1]) / l1]
        const d2 = [(b[0] - v[0]) / l2, (b[1] - v[1]) / l2]
        const turn = Math.acos(
            Math.min(1, Math.max(-1, d1[0] * d2[0] + d1[1] * d2[1]))
        )
        if (!radius || turn < Math.PI / 9) return [v]
        const t = Math.min(radius * Math.tan(turn / 2), l1 / 2, l2 / 2)
        const rr = t / Math.tan(turn / 2)
        const side = Math.sign(d1[0] * d2[1] - d1[1] * d2[0])
        const c = [
            v[0] - d1[0] * t - d1[1] * side * rr,
            v[1] - d1[1] * t + d1[0] * side * rr,
        ]
        const a0 = Math.atan2(v[1] - d1[1] * t - c[1], v[0] - d1[0] * t - c[0])
        const steps = Math.max(2, Math.ceil(turn / (Math.PI / 24)))
        return Array.from({ length: steps + 1 }, (_, s): Point2 => {
            const ang = a0 + (side * turn * s) / steps
            return [c[0] + rr * Math.cos(ang), c[1] + rr * Math.sin(ang)]
        })
    })

/**
 * The outline of a polyline drawn `hw` wide either side, with round ends and
 * mitred joins: a glyph's stroke.
 */
export const band = (poly: Point2[], hw: number) => {
    const dir = (i: number) => {
        const [a, b] = [poly[i], poly[i + 1]]
        const l = Math.hypot(b[0] - a[0], b[1] - a[1])
        return [(b[0] - a[0]) / l, (b[1] - a[1]) / l]
    }
    const n = poly.length
    const left: Point2[] = []
    const right: Point2[] = []
    poly.forEach((p, i) => {
        const d0 = dir(Math.max(0, i - 1))
        const d1 = dir(Math.min(n - 2, i))
        const m = [-(d0[1] + d1[1]), d0[0] + d1[0]]
        const ml = Math.hypot(m[0], m[1])
        const s = hw / ((m[0] / ml) * -d1[1] + (m[1] / ml) * d1[0])
        left.push([p[0] + (m[0] / ml) * s, p[1] + (m[1] / ml) * s])
        right.push([p[0] - (m[0] / ml) * s, p[1] - (m[1] / ml) * s])
    })
    const deg = (d: number[]) => (Math.atan2(d[1], d[0]) * 180) / Math.PI
    const [first, end] = [dir(0), dir(n - 2)]
    const [p0, pn] = [poly[0], poly[n - 1]]
    return [
        ...left,
        ...arc(pn[0], pn[1], hw, deg(end) + 90, deg(end) - 90).slice(1, -1),
        ...right.reverse(),
        ...arc(p0[0], p0[1], hw, deg(first) - 90, deg(first) - 270).slice(
            1,
            -1
        ),
    ]
}

/** The near half of a convex outline, as an open line: a seam round its sides. */
const front = (pts: Point2[]) => {
    const n = pts.length
    const seen = pts.map((a, i) => across(a) - across(pts[(i + 1) % n]) > 1e-6)
    const start = seen.findIndex((v, i) => v && !seen[(i || n) - 1])
    const out = [pts[start]]
    for (let i = start; seen[i % n] && out.length <= n; i++) {
        out.push(pts[(i + 1) % n])
    }
    return out
}

/** A status light: a dot on a face. */
const light = (line: IsoLine, p: Point3, colour = 'var(--success)') =>
    line(p, [p[0] + 0.01, p[1], p[2]], colour, 3.2)

/**
 * A round of radius `r` about (cx, cy) with a stem `hw` either side of
 * y = cy leaving it along +x, the joins rounded with radius `f`: a key's bow,
 * a magnifier's rim. The outline runs from the stem's near edge (y = cy + hw)
 * round the far side to its far edge; the caller adds the stem.
 */
const bow = (cx: number, cy: number, r: number, hw: number, f: number) => {
    const fx = cx + Math.sqrt((r + f) ** 2 - (hw + f) ** 2)
    const a = (Math.atan2(hw + f, fx - cx) * 180) / Math.PI
    return [
        ...arc(fx, cy + hw + f, f, 270, 180 + a),
        ...arc(cx, cy, r, a, 360 - a),
        ...arc(fx, cy - hw - f, f, 180 - a, 90),
    ]
}

/** A tile with a groove round its top: the default. */
const stackScene = buildIsoScene(K, ({ slab, path }) => {
    slab(0, 0, 0, 64, 64, 14, 15)
    path(at(outline(9, 9, 46, 46, 8), 14), { close: true })
})

/** A magnifying glass lying flat over a dashed plate: nothing under it. */
const searchScene = buildIsoScene(K, ({ slab, extrude }) => {
    slab(-22, -38, -14, 76, 76, 4, 18, true)
    const rim = bow(0, 0, 30, 7.5, 6)
    const handle: Point2[] = [
        [rim[rim.length - 1][0], -7.5],
        [70, -7.5],
        [70, 7.5],
        [rim[0][0], 7.5],
    ]
    // Turned so the handle points down and to the right on screen.
    const [c, s] = [Math.cos(Math.PI / 9), Math.sin(Math.PI / 9)]
    extrude(
        rounded([...handle, ...rim], 7.5).map(
            ([x, y]): Point2 => [x * c - y * s, x * s + y * c]
        ),
        0,
        10,
        { holes: [circle(0, 0, 20)] }
    )
})

/** A warning sign lying flat, a mark raised on it and its light red. */
const alertScene = buildIsoScene(K, ({ extrude, line }) => {
    extrude(
        facing(
            32,
            32,
            rounded(
                [
                    [0, 50],
                    [-46, -28],
                    [46, -28],
                ],
                12
            )
        ),
        0,
        12
    )
    extrude(
        facing(
            32,
            32,
            rounded(
                [
                    [-5, 30],
                    [5, 30],
                    [5, 0],
                    [-5, 0],
                ],
                5
            )
        ),
        12,
        3
    )
    extrude(facing(32, 32, circle(0, -12, 5.5, 24)), 12, 3)
    const [x, y] = facing(32, 32, [[0, -28]])[0]
    light(line, [x, y, 6], 'var(--danger)')
})

/** A server with its light on, and a dashed one seated on it: the next. */
const serverScene = buildIsoScene(K, ({ slab, line, extrude }) => {
    slab(0, 0, 0, 68, 52, 17, 10)
    for (const x of [14, 19, 24, 29, 34, 39]) line([x, 52, 5], [x, 52, 12])
    light(line, [54, 52, 8.5])
    extrude(outline(0, 0, 68, 52, 10), 17, 17, { ghost: true, feet: false })
})

/** A node with its bays lit, and a dashed one beside it. */
const nodeScene = buildIsoScene(K, ({ slab, line }) => {
    slab(0, -50, 0, 42, 42, 52, 10, true)
    slab(0, 0, 0, 42, 42, 52, 10)
    for (const z of [13, 26, 39]) {
        line([10, 42, z], [22, 42, z])
        light(line, [31, 42, z])
    }
})

/** An archive box with its lid on and a hand hole in the side. */
const backupScene = buildIsoScene(K, ({ slab, path }) => {
    slab(3, 3, 0, 58, 58, 22, 9)
    path(
        rounded(
            [
                [25, 8],
                [39, 8],
                [39, 14],
                [25, 14],
            ],
            3
        ).map(([x, z]): Point3 => [x, 61, z]),
        { close: true }
    )
    slab(0, 0, 22, 64, 64, 9, 11)
})

/** A disk: a drum with seams round it. */
const storageScene = buildIsoScene(K, ({ slab, path }) => {
    slab(-8, -8, 0, 80, 80, 30, 40)
    for (const z of [10, 20]) path(at(front(circle(32, 32, 40, 52)), z))
})

/** A drive tray with its well empty, and a dashed disc over it. */
const discScene = buildIsoScene(K, ({ slab, extrude }) => {
    slab(-3, -3, 0, 70, 70, 6, 14)
    extrude(outline(-3, -3, 70, 70, 14), 6, 4, {
        holes: [circle(32, 32, 30, 64)],
    })
    extrude(circle(32, 32, 27, 64), 26, 0, {
        holes: [circle(32, 32, 6, 24)],
        ghost: true,
    })
})

/** A key lying flat, and the dashed outline of another on the ground. */
const keyScene = buildIsoScene(K, ({ extrude, path }) => {
    const hw = 5
    // Out along the far edge to the tip, back along the near one past the
    // teeth, then round the bow.
    const key = (cy: number) => {
        const head = bow(16, cy, 16, hw, 3)
        const blade: Point2[] = [
            [head[head.length - 1][0], cy - hw],
            [84, cy - hw],
            [84, cy + hw + 8],
            [77, cy + hw + 8],
            [77, cy + hw],
            [71, cy + hw],
            [71, cy + hw + 6],
            [65, cy + hw + 6],
            [65, cy + hw],
            [head[0][0], cy + hw],
        ]
        return rounded([...blade, ...head], 1.5)
    }
    extrude(key(12), 0, 0, {
        holes: [circle(13, 12, 6.5, 24)],
        ghost: true,
    })
    extrude(key(50), 0, 8, { holes: [circle(13, 50, 6.5, 24)] })
    path([
        [40, 50, 8],
        [80, 50, 8],
    ])
})

/** A shield lying flat, a tick raised on it. */
const shieldScene = buildIsoScene(K, ({ extrude }) => {
    // Each side runs straight down, then curves into the point.
    const side = Array.from({ length: 13 }, (_, i): Point2 => {
        const t = i / 12
        return [34 * (1 - t * t), 12 - 58 * t]
    })
    const shape: Point2[] = [
        [-34, 38],
        [34, 38],
        ...side,
        ...side
            .slice(0, -1)
            .reverse()
            .map(([u, v]): Point2 => [-u, v]),
    ]
    const radii = shape.map((_, i) => (i < 2 ? 7 : i === 14 ? 5 : 0))
    extrude(facing(32, 32, rounded(shape, radii)), 0, 10)
    extrude(
        facing(
            32,
            32,
            band(
                [
                    [-15, 1],
                    [-5, -9],
                    [15, 13],
                ],
                4
            )
        ),
        10,
        3
    )
})

/**
 * An address plate: the taken addresses raised on it, the free ones dashed
 * slots.
 */
const networkScene = buildIsoScene(K, ({ slab, extrude }) => {
    slab(0, 0, 0, 64, 64, 10, 14)
    const free = new Set(['2,1', '0,2', '1,2', '2,2'])
    // Back to front, so a nearer cell covers a farther one.
    for (let s = 0; s <= 4; s++) {
        for (let i = 0; i <= 2; i++) {
            const j = s - i
            if (j < 0 || j > 2) continue
            const cell = outline(4 + i * 20, 4 + j * 20, 16, 16, 4)
            if (free.has(`${i},${j}`)) {
                extrude(cell, 10, 0, { ghost: true })
            } else {
                extrude(cell, 10, 4)
            }
        }
    }
})

/** A coin with a person raised on it, and a dashed coin behind it. */
const peopleScene = buildIsoScene(K, ({ slab, extrude }) => {
    slab(-54, -10, 0, 56, 56, 8, 28, true)
    slab(4, 4, 0, 56, 56, 8, 28)
    extrude(facing(32, 32, circle(0, 11, 8, 32)), 8, 3)
    extrude(facing(32, 32, rounded(arc(0, -18, 17, 0, 180), 3)), 8, 3)
})

/**
 * Two chain links lying flat, each passing over the other once. Each is cut
 * along its length into a far and a near half, so the halves can be drawn
 * in turn: far A, far B, near B, near A. As a ghost, the links are dashed
 * outlines: a relay that is not answering.
 */
export const buildLinkScene = (ghost = false) =>
    buildIsoScene(K, ({ extrude }) => {
        const half = (cx: number, near: boolean): Point2[] => {
            const [first, second] = near
                ? [cx + 14, cx - 14]
                : [cx - 14, cx + 14]
            const a = near ? 0 : 180
            return [
                ...arc(first, 32, 16, a, a + 90),
                ...arc(second, 32, 16, a + 90, a + 180),
                ...arc(second, 32, 8, a + 180, a + 90),
                ...arc(first, 32, 8, a + 90, a),
            ]
        }
        const cut = (p: Point2, q: Point2) =>
            Math.abs(p[1] - 32) < 1e-6 && Math.abs(q[1] - 32) < 1e-6
        extrude(half(26, false), 0, 8, { cut, ghost })
        extrude(half(58, false), 0, 8, { cut, ghost })
        extrude(half(58, true), 0, 8, { cut, ghost })
        extrude(half(26, true), 0, 8, { cut, ghost })
    })

/**
 * A sheet with lines of text grooved into it, a corner folded over (its top
 * is the back of the sheet, so it takes the light side's shade).
 */
const logScene = buildIsoScene(K, ({ extrude, path }) => {
    extrude(
        rounded(
            [
                [0, 0],
                [40, 0],
                [56, 16],
                [56, 70],
                [0, 70],
            ],
            4
        ),
        0,
        5
    )
    extrude(
        rounded(
            [
                [40, 0],
                [56, 16],
                [40, 16],
            ],
            1.5
        ),
        5,
        1.5,
        { top: 'var(--iso-side-light)' }
    )
    for (const [y, l] of [
        [29, 40],
        [40, 40],
        [51, 40],
        [62, 24],
    ]) {
        path([
            [8, y, 5],
            [8 + l, y, 5],
        ])
    }
})

/**
 * A tile with an arrow raised on it, pointing at a dashed tile behind it:
 * where it would go.
 */
const migrateScene = buildIsoScene(K, ({ slab, extrude }) => {
    slab(20, -46, 0, 42, 42, 8, 11, true)
    slab(0, 0, 0, 42, 42, 8, 11)
    // Pointing from this tile's centre to the other's, across the screen.
    const turn = Math.atan2(26, 66)
    const [c, s] = [Math.cos(turn), Math.sin(turn)]
    extrude(
        facing(
            21,
            21,
            rounded(
                [
                    [-15, 3.4],
                    [1, 3.4],
                    [1, 9.5],
                    [15, 0],
                    [1, -9.5],
                    [1, -3.4],
                    [-15, -3.4],
                ],
                1.2
            ).map(([u, v]): Point2 => [u * c - v * s, u * s + v * c])
        ),
        8,
        3
    )
})

/** A tile of sliders: three grooves, a knob on each. */
const templateScene = buildIsoScene(K, ({ slab, path }) => {
    slab(0, 0, 0, 64, 64, 10, 14)
    const knobs = [
        [22, 18],
        [42, 32],
        [30, 46],
    ]
    for (const [, y] of knobs) {
        path([
            [10, y, 10],
            [54, y, 10],
        ])
    }
    for (const [x, y] of knobs) slab(x - 5, y - 5, 10, 10, 10, 5, 5)
})

/**
 * A tile with a prompt raised on it, ">" then "_", printed along the tile's
 * edges so it reads up and to the right. The chevron is narrower than 90
 * degrees: a right angle lying along these axes projects to an L.
 */
const terminalScene = buildIsoScene(K, ({ slab, extrude }) => {
    slab(0, 0, 0, 64, 64, 10, 14)
    const chevron: Point2[] = [
        [-19, 10],
        [-12, 10],
        [-1, 0],
        [-12, -10],
        [-19, -10],
        [-8, 0],
    ]
    const underscore: Point2[] = [
        [3, -10],
        [19, -10],
        [19, -5],
        [3, -5],
    ]
    extrude(lying(32, 32, rounded(chevron, 1.2)), 10, 3)
    extrude(lying(32, 32, rounded(underscore, 1.2)), 10, 3)
})

export const isoScenes = {
    stack: stackScene,
    search: searchScene,
    alert: alertScene,
    server: serverScene,
    node: nodeScene,
    backup: backupScene,
    storage: storageScene,
    disc: discScene,
    key: keyScene,
    shield: shieldScene,
    network: networkScene,
    people: peopleScene,
    link: buildLinkScene(),
    log: logScene,
    migrate: migrateScene,
    template: templateScene,
    terminal: terminalScene,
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
