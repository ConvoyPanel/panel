<script setup lang="ts">
const server = {
  name: '{{ $name }}',
  serverName: '{{ $serverName }}',
  hostname: '{{ $hostname }}',
  ipv4: '{{ $ipv4 }}',
  ipv6: '{{ $ipv6 }}',
  link: '{{ $link }}',
}
</script>

<template>
  <Layout :title="`${server.serverName} is ready`" preheader="Your new server has finished installing.">
    <CardContent>
      <Paragraph>Hello {{ server.name }},</Paragraph>
      <Spacer class="h-2" />
      <Paragraph>{{ server.serverName }} has finished installing and is ready to use.</Paragraph>
      <Spacer class="h-4" />
      <Action :href="server.link">Open in Convoy</Action>
    </CardContent>

    <!--
      Either address can be missing, so each row is wrapped in Blade's @if. The
      hostname is always there, which is why it is the last row.
    -->
    <CardContent variant="rows">
      @if ($ipv4)
      <CardDetail label="IPv4 address" :value="server.ipv4" />
      @endif
      @if ($ipv6)
      <CardDetail label="IPv6 address" :value="server.ipv6" />
      @endif
      <CardDetail label="Hostname" :value="server.hostname" last />
    </CardContent>

    <template #footer>
      You received this because a server was created for your Convoy account.
    </template>
  </Layout>
</template>
