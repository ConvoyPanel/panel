<script setup lang="ts">
import { t } from '../lib/blade'

/* Worded by ServerAddressesChanged: a move can change the addresses, the forwarded ports or both. */
const notice = {
  title: '{{ $title }}',
  text: '{{ $text }}',
  link: '{{ $link }}',
}
const change = { label: '{{ $label }}', to: '{{ $to }}' }
</script>

<template>
  <Layout :title="notice.title" :preheader="notice.text">
    <CardContent>
      <Paragraph>{{ t('Hello :name,', 'name') }}</Paragraph>
      <Spacer class="h-2" />
      <Paragraph>{{ notice.text }}</Paragraph>
      <Spacer class="h-2" />
      <Paragraph>{{ t('Update DNS records, bookmarks and SSH settings that use the old ones.') }}</Paragraph>
      <Spacer class="h-4" />
      <Action :href="notice.link">{{ t('Open in Convoy') }}</Action>
    </CardContent>

    <CardContent variant="rows">
      @foreach ($changes as [$label, $to, $from, $isLast])
      @if ($isLast)
      <CardChange :label="change.label" :to="change.to" :was="t('was :from', 'from')" last />
      @else
      <CardChange :label="change.label" :to="change.to" :was="t('was :from', 'from')" />
      @endif
      @endforeach
    </CardContent>

    <template #footer>
      {{ t('You received this because :server is in your Convoy account.', 'server') }}
    </template>
  </Layout>
</template>
