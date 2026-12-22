<script setup lang="ts">
/**
 * CardContent.tsx: the white card inside the tray, with the tray's 4px gap
 * above it. `rows` has no padding of its own, for a list of CardDetail.
 */
withDefaults(defineProps<{ variant?: 'default' | 'rows' }>(), { variant: 'default' })
</script>

<template>
  <Spacer class="h-1" />
  <table
    class="w-full rounded-card border border-solid border-card-ring bg-card [box-shadow:0_1px_2px_rgba(0,0,0,0.06)] dark:border-card-ring-dark dark:bg-card-dark"
    role="none"
    cellpadding="0"
    cellspacing="0"
  >
    <slot v-if="variant === 'rows'" />
    <tr v-else>
      <td class="p-4">
        <slot />
      </td>
    </tr>
  </table>
</template>
