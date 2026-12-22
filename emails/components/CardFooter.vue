<template>
  <!-- CardFooter.tsx: 13px grey text on the tray, under the card. -->
  <table class="w-full" role="none" cellpadding="0" cellspacing="0">
    <tr>
      <td class="px-4 pt-2 pb-1.5 text-[13px] leading-5 text-muted-foreground dark:text-muted-foreground-dark">
        <slot />
      </td>
    </tr>
  </table>
</template>
