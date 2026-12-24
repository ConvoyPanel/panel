/**
 * The handle a table row is dragged by.
 *
 * `touch-none` is what dnd-kit's pointer sensor needs on a touch screen:
 * without it the browser takes the gesture for a scroll after a few pixels and
 * the drag is canceled. The icon stays 16px; on a touch screen the area that
 * takes the finger reaches 14px past it on every side, 44px in all.
 */
export const dragGrip =
    'text-muted-foreground/50 hover:text-muted-foreground focus-visible:outline-ring relative cursor-grab touch-none focus-visible:outline-2 pointer-coarse:after:absolute pointer-coarse:after:-inset-3.5'
