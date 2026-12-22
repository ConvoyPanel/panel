<script setup lang="ts">
import { t } from '../lib/blade'

const change = {
  ip: '{{ $ipAddress }}',
  resetLink: '{{ $resetLink }}',
}
</script>

<template>
  <Layout :title="t('Your password was changed')" :preheader="t('Every other signed-in device was signed out.')">
    <CardContent>
      <Paragraph>{{ t('The password on your account was just changed, and every other signed-in device was signed out.') }}</Paragraph>
      <Spacer class="h-2" />
      <Paragraph>{{ t('If you made this change, you can ignore this email.') }}</Paragraph>
    </CardContent>

    <!--
      Blade control flow survives the build as plain text: `@` is only special
      to Vue in attribute position, and Maizzle's minifier leaves text nodes
      alone.
    -->
    @if ($ipAddress)
    <CardContent variant="rows">
      <CardDetail :label="t('Requested from')" :value="change.ip" last />
    </CardContent>
    @endif

    <CardContent>
      <Paragraph>
        {{ t("If you didn't, someone else has access to your account. Reset your password now, then review your active sessions and two-factor settings.") }}
      </Paragraph>
      @if ($resetLink)
      <Spacer class="h-4" />
      <Action :href="change.resetLink" variant="outline">{{ t('Reset password') }}</Action>
      @endif
    </CardContent>

    <template #footer>
      {{ t('You received this because your Convoy password changed.') }}
    </template>
  </Layout>
</template>
