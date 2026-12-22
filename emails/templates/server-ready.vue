<script setup lang="ts">
import { t } from '../lib/blade'

const server = {
  hostname: '{{ $hostname }}',
  ipv4: '{{ $ipv4 }}',
  ipv6: '{{ $ipv6 }}',
  link: '{{ $link }}',
}
</script>

<template>
  <Layout :title="t(':server is ready', 'server')" :preheader="t('Your new server has finished installing.')">
    <CardContent>
      <Paragraph>{{ t('Hello :name,', 'name') }}</Paragraph>
      <Spacer class="h-2" />
      <Paragraph>{{ t(':server has finished installing and is ready to use.', 'server') }}</Paragraph>
      <Spacer class="h-4" />
      <Action :href="server.link">{{ t('Open in Convoy') }}</Action>
    </CardContent>

    <!--
      Either address can be missing, so each row is wrapped in Blade's @if. The
      hostname is always there, which is why it is the last row.
    -->
    <CardContent variant="rows">
      @if ($ipv4)
      <CardDetail :label="t('IPv4 address')" :value="server.ipv4" />
      @endif
      @if ($ipv6)
      <CardDetail :label="t('IPv6 address')" :value="server.ipv6" />
      @endif
      <CardDetail :label="t('Hostname')" :value="server.hostname" last />
    </CardContent>

    <template #footer>
      {{ t('You received this because a server was created for your Convoy account.') }}
    </template>
  </Layout>
</template>
