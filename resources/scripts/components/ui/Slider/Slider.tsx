import { cn } from '@/utils'
import { Slider as SliderPrimitive } from '@base-ui/react/slider'

export interface SliderProps {
    'value': number
    'onValueChange': (value: number) => void
    'min': number
    'max': number
    'step'?: number
    'aria-label': string
    'className'?: string
}

/**
 * One number on a 4px track, in the Switch's colors: the filled part and a
 * 16px white thumb. The hit area is 24px tall, 40px on a touch screen.
 */
const Slider = ({
    value,
    onValueChange,
    className,
    'aria-label': label,
    ...props
}: SliderProps) => (
    <SliderPrimitive.Root
        data-slot={'slider'}
        value={value}
        onValueChange={next => onValueChange(Number(next))}
        className={cn('w-full', className)}
        {...props}
    >
        <SliderPrimitive.Control
            // In a sheet, or the sheet would follow the finger too.
            data-base-ui-swipe-ignore={''}
            className={
                'flex h-6 w-full cursor-pointer touch-none items-center select-none pointer-coarse:h-10'
            }
        >
            <SliderPrimitive.Track
                // The track runs 8px past where the thumb's center stops, so
                // the thumb ends flush with it.
                className={
                    'before:bg-control-off relative mx-2 h-1 w-full before:absolute before:-inset-x-2 before:inset-y-0 before:rounded-full'
                }
            >
                <SliderPrimitive.Indicator
                    className={'bg-control-on -ml-2 rounded-full'}
                />
                <SliderPrimitive.Thumb
                    getAriaLabel={() => label}
                    className={
                        'has-focus-visible:shadow-focus size-4 rounded-full bg-white shadow-[0_0_0_1px_rgba(0,6,46,0.2),0_1px_2px_rgba(0,0,0,0.2)] outline-none'
                    }
                />
            </SliderPrimitive.Track>
        </SliderPrimitive.Control>
    </SliderPrimitive.Root>
)

export default Slider
