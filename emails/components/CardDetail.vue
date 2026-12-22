<script setup lang="ts">
/**
 * CardDetail in CardRow.tsx: a 44px row with the label in gray and the value in
 * ink, divided by hairlines. The line is a bottom border that `last` leaves
 * off, so the last row has to be one that always renders.
 */
defineProps<{ label: string; value: string; last?: boolean }>()
</script>

<template>
  <tr>
    <td
      class="border-x-0 border-t-0 border-solid border-border py-3 pr-4 pl-4 align-top text-sm leading-5 whitespace-nowrap text-muted-foreground dark:border-border-dark dark:text-muted-foreground-dark"
      :class="last ? 'border-b-0' : 'border-b'"
      >{{ label }}</td>
    <td
      class="border-x-0 border-t-0 border-solid border-border py-3 pr-4 text-right align-top text-sm leading-5 text-foreground [font-variant-numeric:tabular-nums] dark:border-border-dark dark:text-foreground-dark"
      :class="last ? 'border-b-0' : 'border-b'"
      >{{ value }}</td>
  </tr>
</template>
