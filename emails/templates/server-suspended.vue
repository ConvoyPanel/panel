<script setup lang="ts">
import { t } from '../lib/blade'

const suspension = {
  reason: '{{ $reason }}',
  link: '{{ $link }}',
}
</script>

<template>
  <Layout :title="t(':server is suspended', 'server')" :preheader="t(':server has been stopped and can\'t be used until it\'s unsuspended.', 'server')">
    <CardContent>
      <Paragraph>{{ t('Hello :name,', 'name') }}</Paragraph>
      <Spacer class="h-2" />
      <Paragraph>{{ t(":server has been stopped and can't be used until it's unsuspended.", 'server') }}</Paragraph>
      <Spacer class="h-2" />
      <Paragraph>{{ t('Contact your provider to get access back.') }}</Paragraph>
      <Spacer class="h-4" />
      <Action :href="suspension.link">{{ t('Open in Convoy') }}</Action>
    </CardContent>

    @if ($reason)
    <CardContent variant="rows">
      <CardDetail :label="t('Reason')" :value="suspension.reason" last />
    </CardContent>
    @endif

    <template #footer>
      {{ t('You received this because :server is in your Convoy account.', 'server') }}
    </template>
  </Layout>
</template>
