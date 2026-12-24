const defaultTheme = require('tailwindcss/defaultTheme')

/** @type {import('tailwindcss').Config} */
const config = {
    darkMode: ['class'],
    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './storage/framework/views/*.php',
        './resources/views/**/*.blade.php',
        './resources/scripts/**/*.jsx',
        './resources/scripts/**/*.tsx',
        './resources/scripts/**/*.js',
        './resources/scripts/**/*.ts',
    ],
    theme: {
        container: {
            center: true,
            padding: '2rem',
            screens: {
                '2xl': '1400px',
            },
        },
        extend: {
            // Every color is a CSS variable from resources/scripts/app.css, so `.dark`
            // restates the value once and every class follows. Opacity modifiers
            // (`bg-primary/10`) are mixed with color-mix() and work on all of them.
            colors: {
                'border': 'var(--border)',
                'input': 'var(--input)',
                'ring': 'var(--ring)',
                'background': 'var(--background)',
                'foreground': 'var(--foreground)',
                'label': 'var(--label)',
                'primary': {
                    DEFAULT: 'var(--primary)',
                    foreground: 'var(--primary-foreground)',
                },
                'secondary': {
                    DEFAULT: 'var(--secondary)',
                    foreground: 'var(--secondary-foreground)',
                },
                'destructive': {
                    DEFAULT: 'var(--destructive)',
                    foreground: 'var(--destructive-foreground)',
                },
                'muted': {
                    DEFAULT: 'var(--muted)',
                    foreground: 'var(--muted-foreground)',
                },
                'accent': {
                    DEFAULT: 'var(--accent)',
                    foreground: 'var(--accent-foreground)',
                },
                'popover': {
                    DEFAULT: 'var(--popover)',
                    foreground: 'var(--popover-foreground)',
                },
                'card': {
                    DEFAULT: 'var(--card)',
                    foreground: 'var(--card-foreground)',
                },

                // Neutrals from the redesign handoff. Text: foreground (ink),
                // muted-foreground (secondary), faint, placeholder. Lines: edge
                // (the 20% ring), hairline (10% dividers). Surfaces, outermost
                // first: background (page), panel, tray, card; plus hover,
                // segment (segmented-control track) and field-off (disabled field).
                'faint': 'var(--faint)',
                'placeholder': 'var(--placeholder)',
                'edge': 'var(--edge)',
                'hairline': 'var(--hairline)',
                'segment': 'var(--segment)',
                'tray': 'var(--tray)',
                'hover': 'var(--hover)',
                'panel': 'var(--panel)',
                'field-off': 'var(--field-off)',
                'focus': 'var(--focus)',
                'control': {
                    'off': 'var(--control-off)',
                    'on': 'var(--control-on)',
                    'thumb-off': 'var(--control-thumb-off)',
                    'thumb-on': 'var(--control-thumb-on)',
                },

                // Status. The base color is for dots and fills, `-text` for
                // words on a light surface, `-tint` for the pill behind them.
                'success': {
                    DEFAULT: 'var(--success)',
                    text: 'var(--success-text)',
                    tint: 'var(--success-tint)',
                },
                'warning': {
                    DEFAULT: 'var(--warning)',
                    text: 'var(--warning-text)',
                    tint: 'var(--warning-tint)',
                },
                'danger': {
                    DEFAULT: 'var(--danger)',
                    solid: 'var(--danger-solid)',
                    text: 'var(--danger-text)',
                    tint: 'var(--danger-tint)',
                },
                'info': {
                    text: 'var(--info-text)',
                    tint: 'var(--info-tint)',
                },
                'waiting': 'var(--waiting)',

                'avatar': {
                    'purple': 'var(--avatar-purple)',
                    'purple-foreground': 'var(--avatar-purple-foreground)',
                    'green': 'var(--avatar-green)',
                    'green-foreground': 'var(--avatar-green-foreground)',
                    'teal': 'var(--avatar-teal)',
                    'teal-foreground': 'var(--avatar-teal-foreground)',
                    'pink': 'var(--avatar-pink)',
                    'pink-foreground': 'var(--avatar-pink-foreground)',
                },

                'sidebar': {
                    'DEFAULT': 'var(--sidebar)',
                    'foreground': 'var(--sidebar-foreground)',
                    'primary': 'var(--sidebar-primary)',
                    'primary-foreground': 'var(--sidebar-primary-foreground)',
                    'accent': 'var(--sidebar-accent)',
                    'accent-foreground': 'var(--sidebar-accent-foreground)',
                    'border': 'var(--sidebar-border)',
                    'ring': 'var(--sidebar-ring)',
                },
                'chart': {
                    1: 'var(--chart-1)',
                    2: 'var(--chart-2)',
                    3: 'var(--chart-3)',
                    4: 'var(--chart-4)',
                    5: 'var(--chart-5)',
                    cpu: 'var(--chart-cpu)',
                    memory: 'var(--chart-memory)',
                    disk: 'var(--chart-disk)',
                    bandwidth: 'var(--chart-bandwidth)',
                    network: 'var(--chart-network)',
                },
                // The address-state set from app.css. Mapped (unlike --storage-*, which is only
                // ever a segment color) because these also paint the state pip on every IPAM
                // table row, where a Tailwind class is what the call site wants.
                'address': {
                    assigned: 'var(--address-assigned)',
                    reserved: 'var(--address-reserved)',
                    system: 'var(--address-system)',
                },
            },
            borderRadius: {
                lg: 'var(--radius)',
                md: 'calc(var(--radius) - 2px)',
                sm: 'calc(var(--radius) - 4px)',
                // The redesign's scale, by what wears it.
                dialog: 'var(--radius-dialog)', // 18
                tray: 'var(--radius-tray)', // 12
                panel: 'var(--radius-panel)', // 12
                menu: 'var(--radius-menu)', // 10: menus, popovers, field groups
                card: 'var(--radius-card)', // 8
                control: 'var(--radius-control)', // 8: buttons, inputs, selects
                tile: 'var(--radius-tile)', // 6: tiles, chips, segments
            },
            // The elevation recipes. `shadow-card` and `shadow-focus` go through
            // Tailwind's shadow variable, so `focus-visible:shadow-focus` swaps a
            // control's ring for the focus ring and `ring-*` still composes.
            boxShadow: {
                card: 'var(--elevation-card)',
                tray: 'var(--elevation-tray)',
                panel: 'var(--elevation-panel)',
                glass: 'var(--elevation-glass)',
                dialog: 'var(--elevation-dialog)',
                focus: 'var(--elevation-focus)',
            },
            // The type scale (handoff section 3). Body is text-sm (14/20), set on
            // <body>; card titles, labels and buttons are text-sm font-medium.
            fontSize: {
                resource: [
                    '2rem',
                    {
                        lineHeight: '2.5rem',
                        letterSpacing: '-0.03em',
                        fontWeight: '500',
                    },
                ],
                heading: [
                    '1.5rem',
                    {
                        lineHeight: '2rem',
                        letterSpacing: '-0.02em',
                        fontWeight: '500',
                    },
                ],
                figure: [
                    '1.25rem',
                    {
                        lineHeight: '1.75rem',
                        letterSpacing: '-0.02em',
                        fontWeight: '500',
                    },
                ],
                hint: ['0.8125rem', { lineHeight: '1.25rem' }],
                meta: ['0.75rem', { lineHeight: '1rem' }],
            },
            transitionTimingFunction: {
                drawer: 'var(--ease-drawer)',
            },
            keyframes: {
                'accordion-down': {
                    from: {
                        height: '0',
                    },
                    to: {
                        height: 'var(--radix-accordion-content-height)',
                    },
                },
                'accordion-up': {
                    from: {
                        height: 'var(--radix-accordion-content-height)',
                    },
                    to: {
                        height: '0',
                    },
                },
                'spin-ease': {
                    '0%': { transform: 'rotate(0deg)' },
                    '100%': { transform: 'rotate(360deg)' },
                },
                // A single sliver crossing the whole segmented row. It is one
                // element laid over the segments rather than one per segment:
                // a sliver clipped inside each segment shrinks to nothing at
                // every boundary and swells again on the other side, which is
                // the opposite of what an indeterminate bar should read as.
                // `left` is a percentage of the row, so the width stays put.
                // Travel for the first three quarters of the cycle, then hold
                // off the right edge for the last quarter — a beat between
                // passes, so it reads as a repeating sweep rather than a belt
                // running continuously.
                'pip-sweep': {
                    '0%': { left: '-22%' },
                    '75%': { left: '100%' },
                    '100%': { left: '100%' },
                },
            },
            animation: {
                'accordion-down': 'accordion-down 0.2s ease-out',
                'accordion-up': 'accordion-up 0.2s ease-out',
                'spin-ease': 'spin-ease 1s ease-in-out infinite',
                'pip-sweep': 'pip-sweep 2.4s linear infinite',
            },
            fontFamily: {
                sans: ['Geist Sans', ...defaultTheme.fontFamily.sans],
            },
        },
    },
    plugins: [],
}

module.exports = config
