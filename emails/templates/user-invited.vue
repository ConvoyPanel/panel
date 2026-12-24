<script setup lang="ts">
import { t } from '../lib/blade'

const invite = {
  link: '{{ $link }}',
}
</script>

<template>
  <Layout :title="t('Set up your account')" :preheader="t('An account has been created for you on Convoy.')">
    <CardContent>
      <Paragraph>{{ t('Hello :name,', 'name') }}</Paragraph>
      <Spacer class="h-2" />
      <Paragraph>{{ t('An account has been created for you on Convoy.') }}</Paragraph>
      <Spacer class="h-4" />
      <Action :href="invite.link">{{ t('Set your password') }}</Action>
      <Spacer class="h-4" />
      <Hint>{{ t('This link works once and expires in :expiry.', 'expiry') }}</Hint>
    </CardContent>

    <LinkFallback :href="invite.link" />

    <CardFooter>
      {{ t("If you weren't expecting this, ignore it. Nobody can use the account until its password is set.") }}
    </CardFooter>

    <template #footer>
      {{ t('You received this because an administrator created a Convoy account for this address.') }}
    </template>
  </Layout>
</template>
