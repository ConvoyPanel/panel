/**
 * Builds the design-review page from the shipped Blade views.
 *
 * It reads resources/views/mail, not a preview build, so the page cannot drift
 * from what Laravel sends: the sample data below is substituted into the real
 * template on the way in. A mockup of an email is worth very little, because
 * the whole question is what survives compilation.
 *
 * The dark previews take the built file and re-emit the rules from inside
 * `@media (prefers-color-scheme: dark)` unconditionally. An iframe inherits the
 * host's color scheme and there is no way to force the query per-frame, so
 * this is the only way to show both palettes on one page. The rules already
 * carry `!important` (they have to beat juice's inline styles), so they land
 * exactly as they would in a dark client.
 */
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = dirname(fileURLToPath(import.meta.url))
const views = resolve(here, '../../resources/views/mail')
const OUT = resolve(here, '../preview/index.html')

/** The generated email palette, so the page always wears the one it reviews. */
const tokens = Object.fromEntries(
    [
        ...readFileSync(resolve(here, '../css/tokens.css'), 'utf8').matchAll(
            /--color-([\w-]+): (#[0-9a-f]{6});/g
        ),
    ].map(([, name, value]) => [name, value])
)

/** The review page's own variables for one palette ('' or '-dark'). */
const pagePalette = suffix =>
    Object.entries({
        'bg': 'canvas',
        'card': 'card',
        'fg': 'foreground',
        'muted': 'tray',
        'muted-fg': 'muted-foreground',
        'border': 'border',
        'ring': 'card-ring',
        'primary': 'primary',
        'canvas': 'canvas',
    })
        .map(([name, token]) => `--${name}: ${tokens[token + suffix]};`)
        .join('\n    ')

/** What MailLogoComposer passes to every mail view, as data URIs instead of attachments. */
const logo = name =>
    'data:image/png;base64,' +
    readFileSync(
        resolve(here, `../../resources/images/mail/${name}.png`),
        'base64'
    )

const SHARED = { lang: 'en', logo: logo('logo'), logoDark: logo('logo-dark') }

const EMAILS = [
    {
        file: 'test.blade.php',
        name: 'Mail is working',
        trigger: 'Settings → Mail → Send test email',
        sent_by: 'TestMailMessage',
        height: 520,
        data: {
            host: 'smtp.eu.mailgun.org',
            port: '587',
            encryption: 'STARTTLS',
            fromAddress: 'convoy@example.com',
        },
    },
    {
        file: 'user-invited.blade.php',
        name: 'Set up your account',
        trigger: 'An admin creates a user',
        sent_by: 'UserInvited',
        height: 520,
        data: {
            name: 'Eric',
            link: 'https://convoy.example.com/auth/invite/9f2c1ab4e77d40c8b1e5a0d3f6b84be2c1a77d40',
            expiry: '3 days',
        },
    },
    {
        file: 'password-reset.blade.php',
        name: 'Reset your password',
        trigger: 'Someone uses “Forgot password?” on the sign-in page',
        sent_by: 'PasswordResetRequested',
        height: 520,
        data: {
            name: 'Eric',
            link: 'https://convoy.example.com/auth/reset-password/3b1f0c9e2d7a48f6a5c4e1b2d3f4a5b6c7d8e9f0a1b2c3d4e5f6a7b8c9d0e1f2?email=eric%40example.com',
            expiry: '60 minutes',
        },
    },
    {
        file: 'server-ready.blade.php',
        name: 'Server ready',
        trigger: 'A new server finishes its first install',
        sent_by: 'ServerReady',
        height: 560,
        data: {
            name: 'Eric',
            server: 'web-01',
            hostname: 'web-01.example.com',
            ipv4: '203.0.113.10',
            ipv6: '2001:db8::10',
            link: 'https://convoy.example.com/servers/1a2b3c4d',
        },
    },
    {
        file: 'server-addresses-changed.blade.php',
        name: 'New addresses',
        trigger: 'A move changes a server’s addresses or forwarded ports',
        sent_by: 'ServerAddressesChanged',
        height: 560,
        data: {
            name: 'Eric',
            server: 'web-01',
            title: 'web-01 has new addresses',
            text: 'web-01 was moved on December 23 and its addresses changed.',
            link: 'https://convoy.example.com/servers/1a2b3c4d',
            changes: [
                ['IPv4 address', '198.51.100.24', '203.0.113.24', false],
                [
                    'IPv6 address',
                    '2001:db8:20:7:be24:11ff:fef0:e7d7',
                    '2001:db8:10:42:be24:11ff:fef0:e7d7',
                    true,
                ],
            ],
        },
    },
    {
        file: 'password-changed.blade.php',
        name: 'Password changed',
        trigger: 'A user changes their password',
        sent_by: 'PasswordChanged',
        height: 460,
        data: {
            ipAddress: '203.0.113.42',
            resetLink: 'https://convoy.example.com/auth/forgot-password',
        },
    },
    {
        file: 'email-confirmation.blade.php',
        name: 'Confirm your new email',
        trigger: 'Account → Email → Change',
        sent_by: 'EmailConfirmation',
        height: 520,
        data: {
            email: 'eric@example.com',
            expiresOn: 'December 25, 2026',
            link: 'https://convoy.example.com/auth/confirm-email/9f2c1ab4e77d40c8b1e5a0d3f6b84be2c1a77d40',
        },
    },
    {
        file: 'email-changed.blade.php',
        name: 'Your email was changed',
        trigger: 'The link to the new address is opened',
        sent_by: 'EmailChanged',
        height: 520,
        data: { email: 'eric@example.com', ipAddress: '198.51.100.7' },
    },
    {
        file: 'server-bandwidth.blade.php',
        name: 'Bandwidth is running out',
        trigger: 'A server uses 80% or all of its bandwidth',
        sent_by: 'ServerBandwidth',
        height: 520,
        data: {
            name: 'Eric',
            title: 'web-01 used 80% of its bandwidth',
            text: 'web-01 has used 1.6 TiB of its 2 TiB. When it reaches 2 TiB, it slows down to 1 MB/s until January 23.',
            used: '1.6 TiB of 2 TiB',
            resetsOn: 'January 23, 2027',
            link: 'https://convoy.example.com/servers/94a3d5c3',
        },
    },
    {
        file: 'server-suspended.blade.php',
        name: 'Your server is suspended',
        trigger: 'An admin suspends a server',
        sent_by: 'ServerSuspended',
        height: 520,
        data: {
            name: 'Eric',
            server: 'web-01',
            reason: 'Invoice 1042 is unpaid.',
            link: 'https://convoy.example.com/servers/94a3d5c3',
        },
    },
]

/**
 * Render a Blade view against the sample data. Only the constructs these
 * templates actually use are supported, deliberately: anything more would be a
 * second Blade engine to keep honest.
 */
const renderBlade = (source, data) =>
    source
        .replace(
            /@foreach \(\$(\w+) as \[([^\]]*)\]\)([\s\S]*?)@endforeach/g,
            (_, name, variables, body) =>
                data[name]
                    .map(row =>
                        renderBlade(
                            body,
                            Object.fromEntries(
                                variables
                                    .split(', ')
                                    .map((variable, i) => [
                                        variable.slice(1),
                                        row[i],
                                    ])
                            )
                        )
                    )
                    .join('')
        )
        .replace(
            /@if \(\$(\w+)\)([\s\S]*?)(?:@else([\s\S]*?))?@endif/g,
            (_, name, body, otherwise = '') => (data[name] ? body : otherwise)
        )
        .replace(
            /\{\{ __\('((?:[^'\\]|\\.)*)'(?:, compact\([^)]*\))?\) \}\}/g,
            (_, text) =>
                text
                    .replace(/\\(.)/g, '$1')
                    .replace(/:(\w+)/g, (match, name) => data[name] ?? match)
        )
        .replace(/\{\{\s*\$(\w+)\s*\}\}/g, (match, name) =>
            name in data ? data[name] : match
        )

/** srcdoc parses entities, so escaping these four is enough to embed a whole document. */
const escapeAttr = html =>
    html
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')

/** Lift the dark rules out of their media query so an iframe can show them. */
const forceDark = html => {
    const start = html.indexOf('@media (prefers-color-scheme: dark)')

    if (start === -1) return html

    // Walk braces from the query's opening `{` to find its matching close.
    let depth = 0
    let i = html.indexOf('{', start)
    const open = i

    for (; i < html.length; i++) {
        if (html[i] === '{') depth++
        else if (html[i] === '}' && --depth === 0) break
    }

    const inner = html.slice(open + 1, i)

    return html.replace('</head>', `<style>${inner}</style></head>`)
}

const previews = EMAILS.map(email => {
    const html = renderBlade(readFileSync(resolve(views, email.file), 'utf8'), {
        ...SHARED,
        ...email.data,
    })

    return {
        ...email,
        light: escapeAttr(html),
        dark: escapeAttr(forceDark(html)),
        bytes: Buffer.byteLength(html),
    }
})

const frame = (preview, mode) => `
        <iframe
          class="frame"
          data-mode="${mode}"
          title="${preview.name}, ${mode} mode"
          loading="eager"
          style="height:${preview.height}px"
          srcdoc="${preview[mode]}"
        ></iframe>`

const section = (preview, index) => `
      <section class="email" id="email-${index}">
        <div class="email__meta">
          <p class="eyebrow">${preview.trigger}</p>
          <h2>${preview.name}</h2>
          <dl class="stat">
            <dt>Sent by</dt>
            <dd>${preview.sent_by}</dd>
            <dt>Built</dt>
            <dd>${(preview.bytes / 1024).toFixed(1)} KB</dd>
          </dl>
        </div>
        <div class="email__frames">${frame(preview, 'light')}${frame(preview, 'dark')}</div>
      </section>`

const page = `<title>Convoy emails</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600&family=Geist+Mono:wght@400;500&display=swap" rel="stylesheet">
<style>
  /*
   * The review page wears the same palette it is reviewing, read from
   * css/tokens.css.
   */
  :root {
    ${pagePalette('')}
    --radius: 12px;
    --sans: 'Geist', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
    --mono: 'Geist Mono', ui-monospace, SFMono-Regular, Menlo, monospace;
  }

  @media (prefers-color-scheme: dark) {
    :root:not([data-theme="light"]) {
      ${pagePalette('-dark')}
    }
  }

  :root[data-theme="dark"] {
    ${pagePalette('-dark')}
  }

  * { box-sizing: border-box; }

  body {
    margin: 0;
    background: var(--bg);
    color: var(--fg);
    font-family: var(--sans);
    font-size: 15px;
    line-height: 1.6;
    -webkit-font-smoothing: antialiased;
  }

  .wrap {
    max-width: 1180px;
    margin: 0 auto;
    padding: 40px 24px 96px;
    display: flex;
    flex-direction: column;
    gap: 56px;
  }

  h1, h2, h3 { margin: 0; font-weight: 500; letter-spacing: -0.02em; text-wrap: balance; }
  h1 { font-size: 28px; line-height: 1.2; }
  h2 { font-size: 19px; line-height: 1.3; }
  h3 { font-size: 15px; }
  p { margin: 0; }

  .eyebrow {
    font-family: var(--mono);
    font-size: 11px;
    font-weight: 500;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    color: var(--muted-fg);
  }

  /* Header ----------------------------------------------------------- */
  header { display: flex; flex-direction: column; gap: 20px; }

  .header__lede {
    max-width: 62ch;
    color: var(--muted-fg);
  }

  .header__bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding-top: 20px;
    border-top: 1px solid var(--border);
  }

  .pipeline {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    font-family: var(--mono);
    font-size: 12px;
    color: var(--muted-fg);
  }
  .pipeline span { padding: 3px 8px; background: var(--muted); border-radius: 6px; }
  .pipeline i { font-style: normal; opacity: 0.5; }

  /* Theme toggle ----------------------------------------------------- */
  .toggle {
    display: inline-flex;
    padding: 2px;
    background: var(--muted);
    border-radius: 10px;
    gap: 2px;
  }
  .toggle button {
    appearance: none;
    border: 1px solid transparent;
    background: transparent;
    color: var(--muted-fg);
    font: 500 13px/1 var(--sans);
    padding: 7px 14px;
    border-radius: 8px;
    cursor: pointer;
    transition: background 120ms, color 120ms;
  }
  .toggle button[aria-pressed="true"] {
    background: var(--card);
    color: var(--fg);
    box-shadow: 0 1px 2px rgb(0 0 0 / 0.06);
  }
  .toggle button:focus-visible { outline: 3px solid color-mix(in srgb, var(--primary) 45%, transparent); outline-offset: 1px; }

  /* Email sections --------------------------------------------------- */
  .email {
    display: grid;
    grid-template-columns: 600px minmax(0, 1fr);
    gap: 40px;
    align-items: start;
  }
  .email__frames { order: -1; }

  .frame {
    width: 600px;
    max-width: 100%;
    border: 1px solid var(--ring);
    border-radius: var(--radius);
    background: var(--canvas);
    display: block;
  }
  .frame[data-mode="dark"] { display: none; }
  body[data-preview="dark"] .frame[data-mode="light"] { display: none; }
  body[data-preview="dark"] .frame[data-mode="dark"] { display: block; }

  .email__meta { display: flex; flex-direction: column; gap: 10px; position: sticky; top: 32px; }

  .stat { margin: 4px 0 0; display: flex; gap: 8px; align-items: baseline; }
  .stat dt { font-size: 12px; color: var(--muted-fg); }
  .stat dd { margin: 0; font-family: var(--mono); font-size: 12px; font-variant-numeric: tabular-nums; }

  @media (max-width: 1080px) {
    .email { grid-template-columns: minmax(0, 1fr); gap: 20px; }
    .email__meta { position: static; }
    .email__frames { order: 0; }
  }

  @media (prefers-reduced-motion: reduce) {
    * { transition: none !important; }
  }
</style>

<div class="wrap">
  <header>
    <p class="eyebrow">Convoy · transactional mail</p>
    <h1>Convoy emails</h1>
    <p class="header__lede">
      The panel’s transactional emails, built with Maizzle from its own tokens. Each preview
      below is the shipped Blade view rendered with sample data in an iframe, not a mockup, so what
      you are looking at is what a client receives.
    </p>
    <div class="header__bar">
      <div class="pipeline">
        <span>app.css</span><i>&rarr;</i>
        <span>var() to hex</span><i>&rarr;</i>
        <span>alpha composited</span><i>&rarr;</i>
        <span>@theme</span><i>&rarr;</i>
        <span>Maizzle</span><i>&rarr;</i>
        <span>resources/views/mail</span>
      </div>
      <div class="toggle" role="group" aria-label="Preview palette">
        <button type="button" data-preview="light" aria-pressed="true">Light</button>
        <button type="button" data-preview="dark" aria-pressed="false">Dark</button>
      </div>
    </div>
  </header>
${previews.map(section).join('\n')}
</div>

<script>
  // Palette switch for the previews. The page's own theme follows the viewer's
  // client; this only swaps which iframe is shown.
  const buttons = document.querySelectorAll('.toggle button')

  buttons.forEach((button) => {
    button.addEventListener('click', () => {
      const mode = button.dataset.preview
      document.body.dataset.preview = mode
      buttons.forEach((b) => b.setAttribute('aria-pressed', String(b === button)))
    })
  })

  // Fit each frame to its content. The inline heights above are close enough
  // that nothing jumps, but the real height depends on how the webfont lands.
  const fit = (frame) => {
    try {
      const doc = frame.contentDocument
      if (doc) frame.style.height = doc.documentElement.scrollHeight + 'px'
    } catch {
      /* Same-origin srcdoc, but never let a measurement break the page. */
    }
  }

  document.querySelectorAll('.frame').forEach((frame) => {
    frame.addEventListener('load', () => fit(frame))
    fit(frame)
  })

  // Webfonts settle after first paint and change the height underneath us.
  if (document.fonts) {
    document.fonts.ready.then(() =>
      setTimeout(() => document.querySelectorAll('.frame').forEach(fit), 60)
    )
  }
</script>
`

// The folder is gitignored, so a clean checkout does not have it.
mkdirSync(dirname(OUT), { recursive: true })
writeFileSync(OUT, page)

console.log(
    `preview: ${previews.length} emails embedded, ${(Buffer.byteLength(page) / 1024).toFixed(0)} KB`
)
