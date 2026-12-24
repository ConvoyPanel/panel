<script setup lang="ts">
import { t } from '../lib/blade'

/*
 * No name and no old address: this can go to a stranger, when the new address
 * has a typo in it.
 */
const change = {
  email: '{{ $email }}',
  expiresOn: '{{ $expiresOn }}',
  link: '{{ $link }}',
}
</script>

<template>
  <Layout :title="t('Confirm your new email')" :preheader="t('Open this link to use this address for your Convoy account.')">
    <CardContent>
      <Paragraph>{{ t('Hello,') }}</Paragraph>
      <Spacer class="h-2" />
      <Paragraph>{{ t('Open this link to use this address for your Convoy account. Until then, the account keeps its old address.') }}</Paragraph>
      <Spacer class="h-4" />
      <Action :href="change.link">{{ t('Confirm this address') }}</Action>
    </CardContent>

    <CardContent variant="rows">
      <CardDetail :label="t('Address')" :value="change.email" />
      <CardDetail :label="t('Link expires')" :value="change.expiresOn" last />
    </CardContent>

    <template #footer>
      {{ t("You received this because this address was entered for a Convoy account. If that wasn't you, ignore this email.") }}
    </template>
  </Layout>
</template>
