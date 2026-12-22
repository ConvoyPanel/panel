import { logoPath } from '@/components/ui/Branding/Logo.tsx'

import {
    type IsoProjection,
    K,
    type Point2,
    arc,
    at,
    band,
    buildIsoScene,
    buildLinkScene,
    circle,
    outline,
    rounded,
} from './IsoArt'

/*
 * The actors and marks of the node connectivity diagram: the same solids as
 * the empty states, standing on edge and turned a little to the right, so a
 * row of them reads as things facing each other rather than tiles on a table.
 */

/**
 * Stands a drawing upright, turned `theta` to the right and seen from `phi`
 * above. The generator still extrudes along its own z, which here is the
 * plate's thickness, so `toG` turns face coordinates (h right, v up) into the
 * generator's ground axes. Those sit on the face's diagonal, which keeps the
 * sides the generator takes as facing the viewer (the top and the left) the
 * ones this view shows.
 */
const standing = (theta: number, phi: number) => {
    const [st, ct] = [Math.sin(theta), Math.cos(theta)]
    const [sp, cp] = [Math.sin(phi), Math.cos(phi)]
    const [a, b] = [st * cp, sp]
    const l = Math.hypot(a, b)
    const w = [-a / l, b / l]
    const u = [b / l, a / l]
    const ex = [(w[0] + u[0]) * Math.SQRT1_2, (w[1] + u[1]) * Math.SQRT1_2]
    const ey = [(w[0] - u[0]) * Math.SQRT1_2, (w[1] - u[1]) * Math.SQRT1_2]
    const project: IsoProjection = (gx, gy, gz, k) => {
        const h = gx * ex[0] + gy * ey[0]
        const v = gx * ex[1] + gy * ey[1]
        return [
            (h * ct + gz * st) * k,
            (-v * cp - h * st * sp + gz * ct * sp) * k,
        ]
    }
    return {
        toG: (pts: Point2[]) =>
            pts.map(
                ([h, v]): Point2 => [
                    h * ex[0] + v * ex[1],
                    h * ey[0] + v * ey[1],
                ]
            ),
        project,
    }
}

const RAD = Math.PI / 180
const UP = standing(26 * RAD, 16 * RAD)

/**
 * Flattens an SVG path (M L H V C S Z, either case) into its subpaths, each
 * curve as `steps` points: enough of the path language for a logo.
 */
const flatten = (d: string, steps = 8): Point2[][] => {
    const tokens = d.match(/[a-zA-Z]|-?\d*\.?\d+(?:e[-+]?\d+)?/g) ?? []
    const out: Point2[][] = []
    let cur: Point2[] = []
    let [x, y, sx, sy, px, py] = [0, 0, 0, 0, 0, 0]
    let cmd = ''
    let last = ''
    let i = 0
    const num = () => parseFloat(tokens[i++])
    const cubic = (
        x1: number,
        y1: number,
        x2: number,
        y2: number,
        x3: number,
        y3: number
    ) => {
        for (let s = 1; s <= steps; s++) {
            const t = s / steps
            const m = 1 - t
            cur.push([
                m * m * m * x +
                    3 * m * m * t * x1 +
                    3 * m * t * t * x2 +
                    t * t * t * x3,
                m * m * m * y +
                    3 * m * m * t * y1 +
                    3 * m * t * t * y2 +
                    t * t * t * y3,
            ])
        }
        px = x2
        py = y2
        x = x3
        y = y3
    }
    while (i < tokens.length) {
        if (/[a-zA-Z]/.test(tokens[i])) cmd = tokens[i++]
        const rel = cmd === cmd.toLowerCase()
        const c = cmd.toUpperCase()
        const [ox, oy] = rel ? [x, y] : [0, 0]
        if (c === 'Z') {
            if (cur.length) out.push(cur)
            cur = []
            x = sx
            y = sy
        } else if (c === 'M') {
            if (cur.length) out.push(cur)
            x = sx = num() + ox
            y = sy = num() + oy
            cur = [[x, y]]
            // Further pairs after a move are lines.
            cmd = rel ? 'l' : 'L'
        } else if (c === 'L') {
            x = num() + ox
            y = num() + oy
            cur.push([x, y])
        } else if (c === 'H') {
            x = num() + ox
            cur.push([x, y])
        } else if (c === 'V') {
            y = num() + oy
            cur.push([x, y])
        } else if (c === 'C') {
            const n = [num(), num(), num(), num(), num(), num()]
            cubic(
                n[0] + ox,
                n[1] + oy,
                n[2] + ox,
                n[3] + oy,
                n[4] + ox,
                n[5] + oy
            )
        } else if (c === 'S') {
            const n = [num(), num(), num(), num()]
            // The first handle mirrors the last curve's second.
            const [rx, ry] =
                last === 'C' || last === 'S' ? [2 * x - px, 2 * y - py] : [x, y]
            cubic(rx, ry, n[0] + ox, n[1] + oy, n[2] + ox, n[3] + oy)
        } else {
            throw new Error(`Unsupported path command ${cmd}`)
        }
        last = c
    }
    if (cur.length) out.push(cur)
    return out
}

/**
 * A drawing from a square box `box` units across, centered, scaled to `size`
 * and turned the right way up (SVG's y runs down, a face's v up).
 */
const centered = (pts: Point2[], box: number, size: number) =>
    pts.map(
        ([x, y]): Point2 => [
            ((x - box / 2) * size) / box,
            (-(y - box / 2) * size) / box,
        ]
    )

const [logoOuter, logoHole] = flatten(logoPath)

/*
 * The actors are drawn larger than an empty state's scene, each at the scale
 * that puts the three at about the same height.
 */
const ACTOR = K * 1.44

/** The panel: Convoy's mark raised on a tile's face. */
const panelScene = buildIsoScene(
    ACTOR,
    ({ extrude }) => {
        extrude(UP.toG(outline(-33, -33, 66, 66, 15)), 0, 11)
        extrude(UP.toG(centered(logoOuter, 512, 44)), 11, 3.5, {
            holes: [UP.toG(centered(logoHole, 512, 44))],
        })
    },
    UP.project
)

/*
 * The Proxmox mark: Simple Icons' drawing (CC0), 24 units across, in four
 * pieces. The mark is Proxmox Server Solutions' trademark; it stands for the
 * hypervisor the node runs, as the OS logos stand for a guest's system.
 */
const proxmoxPath =
    'M4.928 1.825c-1.09.553-1.09.64-.07 1.78 5.655 6.295 7.004 7.782 7.107 7.782.139.017 7.971-8.542 8.058-8.801.034-.07-.208-.312-.519-.536-.415-.312-.864-.433-1.712-.467-1.59-.104-2.144.242-4.115 2.455-.899 1.003-1.66 1.833-1.66 1.833-.017 0-.76-.813-1.642-1.798S8.473 2.1 8.127 1.91c-.796-.45-2.421-.484-3.2-.086zM1.297 4.367C.45 4.695 0 5.007 0 5.248c0 .121 1.331 1.678 2.94 3.459 1.625 1.78 2.939 3.268 2.939 3.302 0 .035-1.331 1.522-2.94 3.303C1.314 17.11.017 18.683.035 18.822c.086.467 1.504 1.055 2.541 1.055 1.678-.018 2.058-.312 5.603-4.202 1.78-1.954 3.233-3.614 3.233-3.666 0-.069-1.435-1.694-3.199-3.63-2.3-2.508-3.423-3.632-3.96-3.874-.812-.398-2.126-.467-2.956-.138zm18.467.12c-.502.26-1.764 1.505-3.943 3.891-1.763 1.937-3.199 3.562-3.199 3.631 0 .07 1.453 1.712 3.234 3.666 3.544 3.89 3.925 4.184 5.602 4.202 1.038 0 2.455-.588 2.542-1.055.017-.156-1.28-1.712-2.905-3.493-1.608-1.78-2.94-3.285-2.94-3.32 0-.034 1.332-1.539 2.94-3.32C22.72 6.91 24.017 5.352 24 5.214c-.087-.45-1.366-.968-2.473-1.038-.795-.034-1.21.035-1.763.312zM7.954 16.973c-2.144 2.369-3.908 4.374-3.943 4.46-.034.07.208.312.52.537.414.311.864.432 1.711.467 1.574.103 2.161-.26 4.15-2.508.864-.968 1.608-1.78 1.625-1.78s.761.812 1.643 1.798c2.023 2.248 2.559 2.576 4.132 2.49.848-.035 1.297-.156 1.712-.467.311-.225.553-.467.519-.536-.087-.26-7.92-8.819-8.058-8.801-.069 0-1.867 1.954-4.011 4.34z'

const proxmoxPieces = flatten(proxmoxPath)

/** The node: a chassis with the Proxmox mark raised on its face. */
const nodeScene = buildIsoScene(
    K * 1.2,
    ({ extrude }) => {
        extrude(UP.toG(outline(-30, -37, 60, 74, 11)), 0, 24)
        // Farthest piece first: bottom, right, left, top.
        for (const i of [3, 2, 1, 0]) {
            extrude(UP.toG(centered(proxmoxPieces[i], 24, 42)), 24, 3.5)
        }
    },
    UP.project
)

/** A browser window, a prompt raised on its page: what it opens is a console. */
const browserScene = buildIsoScene(
    ACTOR,
    ({ extrude, path, line }) => {
        extrude(UP.toG(outline(-44, -31, 88, 62, 8)), 0, 7)
        path(
            at(
                UP.toG([
                    [-44, 17],
                    [44, 17],
                ]),
                7
            )
        )
        for (const h of [-36, -29, -22]) {
            const [[x, y]] = UP.toG([[h, 24]])
            line([x, y, 7], [x + 0.01, y, 7], undefined, 3)
        }
        const placed = (pts: Point2[]) =>
            UP.toG(rounded(pts, 1.1).map(([h, v]): Point2 => [h - 1, v - 8]))
        extrude(
            placed([
                [-17, 9],
                [-11, 9],
                [-1, 0],
                [-11, -9],
                [-17, -9],
                [-7, 0],
            ]),
            7,
            3
        )
        extrude(
            placed([
                [3, -9],
                [17, -9],
                [17, -4.5],
                [3, -4.5],
            ]),
            7,
            3
        )
    },
    UP.project
)

/** The marks sit on a line, so they are drawn smaller than the actors. */
const MARK = 0.72

/**
 * A padlock, closed or with its shackle lifted out, its keyhole in `color`.
 * The legs run down into the body: they are drawn over its top face, then the
 * front face goes back on so its top edge crosses in front of them.
 */
const lockScene = (open: boolean, color: string) =>
    buildIsoScene(
        MARK,
        ({ extrude }) => {
            const lift = open ? 9 : 0
            const body = UP.toG(
                rounded(
                    [
                        [-15, 8],
                        [15, 8],
                        [15, -16],
                        [-15, -16],
                    ],
                    4
                )
            )
            const shackle = band(
                [
                    [-7, 2],
                    [-7, 14 + lift],
                    ...arc(0, 14 + lift, 7, 180, 0, 12).slice(1),
                    [7, open ? 19 : 2],
                ],
                2.6
            )
            extrude(body, 0, 10)
            extrude(UP.toG(shackle), 3, 4)
            extrude(body, 9.9, 0.1)
            extrude(UP.toG(circle(0, -4, 4, 20)), 10, 2, { top: color })
        },
        UP.project
    )

/** A disc with a cross raised on it: a path that is failing. */
const failScene = buildIsoScene(
    MARK * 0.6,
    ({ extrude }) => {
        extrude(UP.toG(circle(0, 0, 17, 40)), 0, 7)
        const strokes: Point2[][] = [
            [
                [-7, -7],
                [7, 7],
            ],
            [
                [-7, 7],
                [7, -7],
            ],
        ]
        for (const stroke of strokes) {
            extrude(UP.toG(band(stroke, 2.6)), 7, 2, { top: 'var(--danger)' })
        }
    },
    UP.project
)

/** Built once at module load; they are static. */
export const standingScenes = {
    panel: panelScene,
    node: nodeScene,
    browser: browserScene,
    /** A relay is the chain links from the relays page, lying as they do there. */
    relay: buildLinkScene(),
    relayGhost: buildLinkScene(true),
    lock: lockScene(false, 'var(--success)'),
    lockWarning: lockScene(false, 'var(--warning)'),
    lockUnknown: lockScene(false, 'var(--iso-ghost)'),
    lockOpen: lockScene(true, 'var(--warning)'),
    fail: failScene,
}

export type StandingSceneName = keyof typeof standingScenes
