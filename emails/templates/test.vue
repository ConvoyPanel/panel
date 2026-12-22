<script setup lang="ts">
/*
 * Blade expressions, not preview data. The build emits a .blade.php straight
 * into resources/views/mail, so what the design review renders and what
 * Laravel sends are the same file; scripts/build-preview.mjs substitutes
 * sample values on its way into the review page rather than the other way
 * round.
 *
 * Every binding is a flat scalar on purpose. `{{ $server->name }}` would put a
 * `>` inside a Vue text interpolation and come out entity-encoded, so the
 * Mailable flattens its view data instead.
 */
const mail = {
  host: '{{ $host }}',
  port: '{{ $port }}',
  encryption: '{{ $encryption }}',
  from: '{{ $fromAddress }}',
}
</script>

<template>
  <Layout title="Mail is working" preheader="Convoy sent this email with these settings.">
    <CardContent>
      <Paragraph>Convoy sent this email with these settings.</Paragraph>
    </CardContent>

    <CardContent variant="rows">
      <CardDetail label="Host" :value="mail.host" />
      <CardDetail label="Port" :value="mail.port" />
      <CardDetail label="Encryption" :value="mail.encryption" />
      <CardDetail label="From" :value="mail.from" last />
    </CardContent>

    <template #footer>
      You received this because someone sent a test email from the mail settings in Convoy.
    </template>
  </Layout>
</template>
