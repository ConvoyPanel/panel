<script setup lang="ts">
import { t } from '../lib/blade'

/* Worded by ServerBandwidth, since both differ between 80% and the limit. */
const notice = {
  title: '{{ $title }}',
  text: '{{ $text }}',
  used: '{{ $used }}',
  resetsOn: '{{ $resetsOn }}',
  link: '{{ $link }}',
}
</script>

<template>
  <Layout :title="notice.title" :preheader="notice.text">
    <CardContent>
      <Paragraph>{{ t('Hello :name,', 'name') }}</Paragraph>
      <Spacer class="h-2" />
      <Paragraph>{{ notice.text }}</Paragraph>
      <Spacer class="h-4" />
      <Action :href="notice.link">{{ t('Open in Convoy') }}</Action>
    </CardContent>

    <CardContent variant="rows">
      <CardDetail :label="t('Used')" :value="notice.used" />
      <CardDetail :label="t('Resets on')" :value="notice.resetsOn" last />
    </CardContent>

    <template #footer>
      {{ t('You received this because you own this server in Convoy.') }}
    </template>
  </Layout>
</template>
