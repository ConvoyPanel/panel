import { cva } from 'class-variance-authority'

// A field's label: 13/20, medium, ink, 6px above its control (Components
// board, "Fields"). Row labels (a switch row, a limit, a checkbox card) are
// 14px and set that themselves.
const labelVariants = cva(
    'flex items-center gap-2 text-hint font-medium text-foreground select-none group-data-[disabled=true]:pointer-events-none group-data-[disabled=true]:opacity-50 peer-disabled:cursor-not-allowed peer-disabled:opacity-50'
)

export default labelVariants
