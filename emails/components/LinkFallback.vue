<script setup lang="ts">
/** The button's address in full, for a client or a mail gateway that breaks the button. */
defineProps<{ href: string }>()
</script>

<template>
  <CardContent>
    <Hint>If the button doesn't work, paste this link into your browser:</Hint>
    <p class="m-0 mt-1 text-[13px] leading-5 break-all text-foreground dark:text-foreground-dark">{{ href }}</p>
  </CardContent>
</template>
