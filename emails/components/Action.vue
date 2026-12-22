<script setup lang="ts">
/**
 * The full-width button from the sign-in page (Button.variants.ts, `default`
 * and `outline`): 36px tall, and 44px on a phone, where it is a thumb target.
 *
 * The fill is on the cell and the padding on the link, so the whole button is
 * clickable. Outlook ignores padding on a link and reads `mso-padding-alt` on
 * the cell instead.
 */
withDefaults(defineProps<{ href: string; variant?: 'default' | 'outline' }>(), { variant: 'default' })
</script>

<template>
  <table class="w-full" role="none" cellpadding="0" cellspacing="0">
    <tr>
      <td
        class="rounded-control border border-solid text-center [mso-padding-alt:7px_16px]"
        :class="
          variant === 'outline'
            ? 'border-card-ring bg-card [box-shadow:0_1px_2px_rgba(0,0,0,0.06)] dark:border-card-ring-dark dark:bg-card-dark'
            : 'border-primary bg-primary [box-shadow:0_1px_2px_rgba(0,0,0,0.3)] dark:border-primary-dark dark:bg-primary-dark'
        "
      >
        <a
          :href="href"
          class="block px-4 py-[7px] text-sm leading-5 font-medium no-underline sm:py-[11px]"
          :class="
            variant === 'outline'
              ? 'text-foreground dark:text-foreground-dark'
              : 'text-primary-foreground dark:text-primary-foreground-dark'
          "
          ><slot
        /></a>
      </td>
    </tr>
  </table>
</template>
