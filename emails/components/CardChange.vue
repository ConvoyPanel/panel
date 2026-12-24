<script setup lang="ts">
/**
 * CardDetail for a value that changed: the new one, and small under it what it
 * was, as WasLine in features/servers/components/Was.tsx. On a phone the label
 * goes above them, since an IPv6 address needs the whole width.
 */
defineProps<{ label: string; to: string; was: string; last?: boolean }>()
</script>

<template>
  <tr>
    <td
      class="border-x-0 border-t-0 border-solid border-border py-3 pr-4 pl-4 align-top text-sm leading-5 whitespace-nowrap text-muted-foreground sm:block sm:border-b-0 sm:pb-0 sm:text-[13px] sm:leading-[18px] dark:border-border-dark dark:text-muted-foreground-dark"
      :class="last ? 'border-b-0' : 'border-b'"
      >{{ label }}</td>
    <td
      class="border-x-0 border-t-0 border-solid border-border py-3 pr-4 text-right align-top text-sm leading-5 text-foreground [font-variant-numeric:tabular-nums] sm:block sm:pt-[2px] sm:pl-4 sm:text-left dark:border-border-dark dark:text-foreground-dark"
      :class="last ? 'border-b-0' : 'border-b'"
      >{{ to }}<div class="text-[13px] leading-[18px] text-muted-foreground dark:text-muted-foreground-dark">{{ was }}</div></td>
  </tr>
</template>
