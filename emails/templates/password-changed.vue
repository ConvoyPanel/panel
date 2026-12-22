<script setup lang="ts">
const change = {
  ip: '{{ $ipAddress }}',
  resetLink: '{{ $resetLink }}',
}
</script>

<template>
  <Layout title="Your password was changed" preheader="Every other signed-in device was signed out.">
    <CardContent>
      <Paragraph>The password on your account was just changed, and every other signed-in device was signed out.</Paragraph>
      <Spacer class="h-2" />
      <Paragraph>If you made this change, you can ignore this email.</Paragraph>
    </CardContent>

    <!--
      Blade control flow survives the build as plain text: `@` is only special
      to Vue in attribute position, and Maizzle's minifier leaves text nodes
      alone.
    -->
    @if ($ipAddress)
    <CardContent variant="rows">
      <CardDetail label="Requested from" :value="change.ip" last />
    </CardContent>
    @endif

    <CardContent>
      <Paragraph>
        If you didn't, someone else has access to your account. Reset your password now, then
        review your active sessions and two-factor settings.
      </Paragraph>
      @if ($resetLink)
      <Spacer class="h-4" />
      <Action :href="change.resetLink" variant="outline">Reset password</Action>
      @endif
    </CardContent>

    <template #footer>
      You received this because your Convoy password changed.
    </template>
  </Layout>
</template>
