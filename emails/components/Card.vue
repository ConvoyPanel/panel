<template>
  <!--
    The tray (Card.tsx): `rounded-tray bg-tray p-1` holding a title row, one or
    more cards and a footer. Its inset shadow is drawn as a border, because
    Outlook ignores box-shadow. Everything is a table cell for the same reason:
    Outlook ignores padding on a div.
  -->
  <table
    class="w-full rounded-tray border border-solid border-tray-ring bg-tray dark:border-tray-ring-dark dark:bg-tray-dark"
    role="none"
    cellpadding="0"
    cellspacing="0"
  >
    <tr>
      <td class="p-1">
        <slot />
      </td>
    </tr>
  </table>
</template>
