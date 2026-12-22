<script setup lang="ts">
const reset = {
  name: '{{ $name }}',
  link: '{{ $link }}',
  expiry: '{{ $expiry }}',
}
</script>

<template>
  <Layout title="Reset your password" preheader="Someone asked to reset the password on your Convoy account.">
    <CardContent>
      <Paragraph>Hello {{ reset.name }},</Paragraph>
      <Spacer class="h-2" />
      <Paragraph>Someone asked to reset the password on your Convoy account.</Paragraph>
      <Spacer class="h-4" />
      <Action :href="reset.link">Choose a new password</Action>
      <Spacer class="h-4" />
      <Hint>This link works once and expires in {{ reset.expiry }}.</Hint>
    </CardContent>

    <LinkFallback :href="reset.link" />

    <CardFooter>
      If you didn't ask for this, ignore it. Your password stays the same unless the link is used.
    </CardFooter>

    <template #footer>
      You received this because a password reset was requested for this address on Convoy.
    </template>
  </Layout>
</template>
