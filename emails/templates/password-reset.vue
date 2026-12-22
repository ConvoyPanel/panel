<script setup lang="ts">
import { t } from '../lib/blade'

const reset = {
  link: '{{ $link }}',
}
</script>

<template>
  <Layout :title="t('Reset your password')" :preheader="t('Someone asked to reset the password on your Convoy account.')">
    <CardContent>
      <Paragraph>{{ t('Hello :name,', 'name') }}</Paragraph>
      <Spacer class="h-2" />
      <Paragraph>{{ t('Someone asked to reset the password on your Convoy account.') }}</Paragraph>
      <Spacer class="h-4" />
      <Action :href="reset.link">{{ t('Choose a new password') }}</Action>
      <Spacer class="h-4" />
      <Hint>{{ t('This link works once and expires in :expiry.', 'expiry') }}</Hint>
    </CardContent>

    <LinkFallback :href="reset.link" />

    <CardFooter>
      {{ t("If you didn't ask for this, ignore it. Your password stays the same unless the link is used.") }}
    </CardFooter>

    <template #footer>
      {{ t('You received this because a password reset was requested for this address on Convoy.') }}
    </template>
  </Layout>
</template>
