<script setup lang="ts">
/**
 * The email shell, laid out like the sign-in page (routes/auth.tsx): the logo
 * and wordmark, centered over one tray on the white page, then a line saying why
 * the message was sent.
 *
 * Deliberately not Maizzle's built-in `<Layout>` — that one hardcodes Inter
 * from Google Fonts and imports the stock Tailwind theme, and we need Geist
 * and the panel's generated tokens instead. `<Head>` still supplies charset,
 * viewport and the Apple reformatting opt-out, so none of those are repeated
 * here.
 */
defineProps<{
    /** The inbox preview line. Always set one; clients fall back to body text. */
    preheader: string
    /** The tray's title, and the accessible name for the message. */
    title: string
}>()

/** The language the email is sent in, set by MailLogoComposer. */
const lang = '{{ $lang }}'
const logo = '{{ $logo }}'
const logoDark = '{{ $logoDark }}'
</script>

<template>
    <Html :lang="lang">
        <Head>
            <meta
                name="format-detection"
                content="telephone=no, date=no, address=no, email=no, url=no"
            />
            <!--
              Opt in to both schemes so Apple Mail and Outlook mac/iOS use the
              dark palette instead of running their own inversion over the
              light one, which is what mangles a tinted-neutral palette.
            -->
            <meta name="color-scheme" content="light dark" />
            <meta name="supported-color-schemes" content="light dark" />
            <link rel="preconnect" href="https://fonts.googleapis.com" />
            <link
                rel="preconnect"
                href="https://fonts.gstatic.com"
                crossorigin="anonymous"
            />
            <link
                href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600&display=swap"
                rel="stylesheet"
                media="screen"
            />
            <!--[if mso]>
                <style>
                    td,th,div,p,a,h1,h2,h3,h4,h5,h6 { font-family: 'Segoe UI', sans-serif; mso-line-height-rule: exactly; }
                </style>
            <![endif]-->
        </Head>
        <body
            class="m-0 w-full bg-canvas p-0 [word-break:break-word] dark:bg-canvas-dark"
        >
            <Tailwind>
                <template #config>
                    @import '@maizzle/tailwindcss'; @import '../css/tokens.css';
                </template>

                <div
                    role="article"
                    aria-roledescription="email"
                    :aria-label="title"
                    :lang="lang"
                    class="bg-canvas font-sans text-sm text-foreground dark:bg-canvas-dark dark:text-foreground-dark"
                >
                    <Preheader>{{ preheader }}</Preheader>

                    <Container class="box-border max-w-[528px] px-6 py-12 sm:px-4 sm:py-8">
                        <!--
                          LogoWithName.tsx. The mark is an attached PNG, since
                          Gmail and Outlook do not draw SVG; MailLogoComposer
                          fills in the sources. The dark one is for clients that
                          honor the dark palette. Its alt text is empty because
                          the wordmark beside it is the name.
                        -->
                        <table
                            class="mx-auto"
                            role="none"
                            align="center"
                            cellpadding="0"
                            cellspacing="0"
                        >
                            <tr>
                                <td class="pr-[9px] align-middle leading-none">
                                    <img
                                        :src="logo"
                                        width="18"
                                        height="18"
                                        alt=""
                                        class="inline-block align-middle dark:hidden"
                                    />
                                    <NotOutlook>
                                        <img
                                            :src="logoDark"
                                            width="18"
                                            height="18"
                                            alt=""
                                            class="hidden align-middle dark:inline-block"
                                        />
                                    </NotOutlook>
                                </td>
                                <td
                                    class="align-middle text-[15px] leading-6 font-semibold tracking-[-0.01em] text-foreground dark:text-foreground-dark"
                                >
                                    Convoy
                                </td>
                            </tr>
                        </table>

                        <Spacer class="h-6" />

                        <Card>
                            <CardHeader :title="title" />
                            <slot />
                        </Card>

                        <Spacer class="h-6" />

                        <p
                            class="m-0 px-4 text-center text-[13px] leading-5 text-muted-foreground dark:text-muted-foreground-dark"
                        >
                            <slot name="footer" />
                        </p>
                    </Container>
                </div>
            </Tailwind>
        </body>
    </Html>
</template>
