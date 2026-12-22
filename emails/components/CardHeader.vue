<script setup lang="ts">
/** CardHeader.tsx and CardTitle.tsx: a 14/20 medium title, `px-4 pt-2 pb-1`. */
defineProps<{ title: string }>()
</script>

<template>
  <table class="w-full" role="none" cellpadding="0" cellspacing="0">
    <tr>
      <td class="px-4 pt-2 pb-1">
        <h1 class="m-0 text-sm leading-5 font-medium text-foreground dark:text-foreground-dark">{{ title }}</h1>
      </td>
    </tr>
  </table>
</template>
